<?php

declare(strict_types=1);

namespace App\Modules\Booking\Learners;

use App\Modules\Booking\Support\ExternalLearner;
use App\Modules\Booking\Support\TutoringAccess;
use App\Modules\Booking\Support\TutoringCalendar;
use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\PersonType;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\IdentityApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Str;

/**
 * External learners (Kotlin `LearnerService`, R26.2): sign up with a phone verified by OTP, keep a minimal profile, and, when
 * under 18, need their guardian's consent before booking (C14, Law 151/2020). The guardian proves the consent by the code
 * sent to their phone, which the learner enters; the consent is recorded in the identity consent ledger against the
 * guardian's account.
 */
final readonly class LearnerService
{
    public const string CONSENT_POLICY = 'tutoring-guardian-consent/1';

    public const int MIN_AGE = 6;

    private const string PHONE = '/^\+[1-9][0-9]{7,14}$/';

    public function __construct(
        private TutoringAccess $access,
        private IdentityApi $identity,
        private TenancyApi $tenancy,
        private TutoringCalendar $calendar,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * @param  array{tenantCode: string, challengeId: string, code: string, fullName: string, birthDate: CarbonImmutable, guardianPhone: string|null, locale: string|null}  $b
     * @return array{accessToken: string, refreshToken: string, expiresIn: int, tokenType: string}
     */
    public function register(array $b, ?string $ip, ?string $device): array
    {
        $tenantId = $this->tenancy->findTenantIdByCode(trim($b['tenantCode'])) ?? throw new NotFoundProblem('Tenant', $b['tenantCode']);
        $name = (string) preg_replace('/\s+/u', ' ', trim($b['fullName']));
        $length = mb_strlen($name);
        if ($length < 3 || $length > 120) {
            throw new DomainProblem('invalid-name', 'Write the full name (3 to 120 characters)');
        }
        $current = $this->context->current();
        $public = new RequestContext($tenantId, locale: $current->locale ?? 'ar', requestId: $current?->requestId);
        // A failed code must count against the challenge, so verification commits on its own before any other check fails.
        $phone = $this->context->runWith($public, function () use ($b): string {
            if (! $this->tenancy->isEnabled('tutoring')) {
                throw new NotFoundProblem('Tenant', $b['tenantCode']);
            }

            return $this->identity->verifyOtp($b['challengeId'], trim($b['code']), 'SIGNUP');
        });
        if (preg_match(self::PHONE, $phone) !== 1) {
            throw new DomainProblem('phone-required', 'Sign up with a mobile number');
        }

        return $this->context->runWith($public, fn (): array => TenantDB::transaction(function () use ($b, $name, $phone, $tenantId, $ip, $device): array {
            $today = $this->calendar->today();
            if (! $b['birthDate']->isBefore($today->subYears(self::MIN_AGE)->addDay()) || $b['birthDate']->isBefore($today->subYears(100))) {
                throw new DomainProblem('invalid-birth-date', 'Check the birth date');
            }
            $minor = $b['birthDate']->addYears(18)->isAfter($today);
            $guardianPhone = $b['guardianPhone'] === null || trim($b['guardianPhone']) === '' ? null : trim($b['guardianPhone']);
            if ($minor) {
                if ($guardianPhone === null || preg_match(self::PHONE, $guardianPhone) !== 1) {
                    throw new DomainProblem('guardian-phone-required', "A learner under 18 needs a guardian's mobile number");
                }
                if ($guardianPhone === $phone) {
                    throw new DomainProblem('guardian-phone-required', "The guardian's number must differ from the learner's");
                }
            }
            if (TenantDB::table('booking_external_learner')->where('phone_e164', $phone)->whereNull('deleted_at')->exists()) {
                throw new ConflictProblem('already-registered', 'This number is already registered; sign in with it');
            }
            $branches = $this->tenancy->branches();
            if ($branches === []) {
                throw new DomainProblem('no-branch', 'The institution has no branch yet');
            }
            $branch = $branches[0]->id;
            $learnerId = (string) Str::uuid7();
            $locale = $b['locale'] ?? 'ar';
            $userId = $this->identity->ensureUser(new EnsureUser($name, phone: $phone, locale: $locale, personType: PersonType::ExternalLearner, personId: $learnerId));
            $this->identity->grantSystemRole($userId, 'external-learner', ScopeType::Self, $learnerId);
            $now = Instant::toDb($this->calendar->now());
            $challenge = $minor ? $this->identity->sendOtp($guardianPhone, 'SIGNUP', $locale) : null;
            TenantDB::insert('booking_external_learner', [
                'id' => $learnerId, 'user_id' => $userId, 'full_name' => $name, 'phone_e164' => $phone, 'birth_date' => $b['birthDate']->toDateString(),
                'home_branch_id' => $branch, 'guardian_phone' => $minor ? $guardianPhone : null, 'guardian_challenge_id' => $challenge,
                'consent_requested_at' => $minor ? $now : null, 'created_at' => $now, 'created_by' => $userId, 'updated_at' => $now, 'updated_by' => $userId,
            ]);
            $this->audit->record('tutoring.learner.register', 'ExternalLearner', $learnerId, after: ['minor' => $minor], tenantId: $tenantId);
            $t = $this->identity->issueTokens($userId, $device, $ip);

            return ['accessToken' => $t->accessToken, 'refreshToken' => $t->refreshToken, 'expiresIn' => $t->expiresIn, 'tokenType' => $t->tokenType];
        }));
    }

    private function me(): ExternalLearner
    {
        $s = $this->context->require()->scope;
        $self = $s->kind === AccessScope::SELF ? $s->personId : null;
        if ($self === null) {
            throw new NotFoundProblem('ExternalLearner', 'me');
        }

        return $this->access->external($self) ?? throw new NotFoundProblem('ExternalLearner', $self);
    }

    /** @return array<string, mixed> */
    public function profile(): array
    {
        return $this->view($this->me());
    }

    /** @return array<string, mixed> */
    private function view(ExternalLearner $l): array
    {
        return [
            'id' => $l->id, 'fullName' => $l->fullName, 'phone' => $l->phone, 'birthDate' => $l->birthDate->toDateString(),
            'minor' => $l->isMinor($this->calendar->today()), 'guardianConsent' => $this->consentState($l),
            'guardianPhone' => $l->guardianPhone === null ? null : self::mask($l->guardianPhone),
        ];
    }

    private static function mask(string $phone): string
    {
        $length = mb_strlen($phone);

        return mb_substr($phone, 0, 4).str_repeat('•', max(0, $length - 7)).mb_substr($phone, max(0, $length - 3));
    }

    public function consentState(ExternalLearner $l): string
    {
        return match (true) {
            ! $l->isMinor($this->calendar->today()) => 'NOT_NEEDED',
            $l->guardianConsentId !== null && $this->identity->hasConsent($l->userId, 'TUTORING') => 'GIVEN',
            default => 'PENDING',
        };
    }

    /**
     * The learner enters the code their guardian received; that records the guardian's consent.
     *
     * @return array<string, mixed>
     */
    public function confirmConsent(string $code): array
    {
        $l = $this->me();
        if (! $l->isMinor($this->calendar->today())) {
            throw new DomainProblem('consent-not-needed', "Adults do not need a guardian's consent");
        }
        if ($this->consentState($l) === 'GIVEN') {
            return $this->view($l);
        }
        $challenge = $l->guardianChallengeId ?? throw new DomainProblem('consent-code-missing', 'Ask for a new code for your guardian');
        // The attempt is recorded even if the code is wrong, so a guessed code burns the challenge's attempts.
        $phone = $this->identity->verifyOtp($challenge, trim($code), 'SIGNUP');
        if ($phone !== $l->guardianPhone) {
            throw new DomainProblem('consent-code-missing', 'Ask for a new code for your guardian');
        }

        return TenantDB::transaction(function () use ($l, $phone): array {
            $guardian = $this->identity->ensureUser(new EnsureUser("ولي أمر {$l->fullName}", phone: $phone, locale: 'ar'));
            $consent = $this->identity->recordConsent($l->userId, $guardian, 'TUTORING', self::CONSENT_POLICY);
            $now = Instant::toDb($this->calendar->now());
            TenantDB::table('booking_external_learner')->where('id', $l->id)->update([
                'guardian_user_id' => $guardian, 'guardian_consent_id' => $consent, 'guardian_challenge_id' => null,
                'version' => new Expression('version + 1'), 'updated_at' => $now, 'updated_by' => $l->userId,
            ]);
            $this->audit->record('tutoring.learner.guardian-consent', 'ExternalLearner', $l->id, after: ['consent' => $consent]);

            return $this->view($this->access->external($l->id) ?? $l);
        });
    }

    /** @return array<string, mixed> */
    public function resendConsent(): array
    {
        $l = $this->me();
        if (! $l->isMinor($this->calendar->today())) {
            throw new DomainProblem('consent-not-needed', "Adults do not need a guardian's consent");
        }
        if ($this->consentState($l) === 'GIVEN') {
            return $this->view($l);
        }
        $phone = $l->guardianPhone ?? throw new DomainProblem('guardian-phone-required', 'No guardian number on file');

        return TenantDB::transaction(function () use ($l, $phone): array {
            $challenge = $this->identity->sendOtp($phone, 'SIGNUP', $this->context->require()->locale);
            $now = Instant::toDb($this->calendar->now());
            TenantDB::table('booking_external_learner')->where('id', $l->id)->update([
                'guardian_challenge_id' => $challenge, 'consent_requested_at' => $now,
                'version' => new Expression('version + 1'), 'updated_at' => $now,
            ]);

            return $this->view($l);
        });
    }
}
