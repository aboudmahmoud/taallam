<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Api\OtpSender;
use App\Modules\Identity\Models\OtpChallenge;
use App\Modules\Identity\Models\OtpPurpose;
use App\Modules\Identity\Models\PhoneChallenge;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\RunMode;
use App\Platform\Tenancy\DirectoryLookup;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Sign-in for the student and parent apps (ADR-0025, Kotlin `PhoneSignIn`): the person proves
 * the phone first, and only then learns which institutions have an account for it. Nothing about
 * accounts is told before the code is right.
 */
final readonly class PhoneSignIn
{
    private const int TTL_SECONDS = 5 * 60;

    private const int PER_HOUR = 5;

    private const int RESEND_SECONDS = 60;

    public function __construct(
        private AuthService $auth,
        private TenancyApi $tenancy,
        private TenantContext $context,
        private OtpSender $sender,
        private RunMode $mode,
    ) {}

    public function requestCode(string $phone, string $locale): OtpIssued
    {
        if (preg_match('/^\+[1-9][0-9]{7,14}$/', $phone) !== 1) {
            throw new InvalidArgumentException('phone must be in E.164 form');
        }
        $now = CarbonImmutable::now();
        $code = (string) random_int(100000, 999999);
        $expires = $now->addSeconds(self::TTL_SECONDS);
        [$challenge, $institutions] = TenantDB::transaction(function () use ($phone, $now, $code, $expires): array {
            PhoneChallenge::query()->where('phone_e164', $phone)->where('created_at', '<', $now->subDay())->delete();
            $recent = PhoneChallenge::query()->where('phone_e164', $phone)->where('created_at', '>', $now->subHour())->count();
            if ($this->mode->guarded() && $recent >= self::PER_HOUR) {
                throw new DomainProblem('rate-limited', 'Too many codes requested; try again later');
            }
            $challenge = PhoneChallenge::query()->create([
                'phone_e164' => $phone, 'code_hash' => AuthService::sha256($code), 'created_at' => $now, 'expires_at' => $expires,
            ]);

            return [$challenge, $this->directory($phone)];
        });
        // The answer is the same for an unknown number: it only never receives a code.
        $known = array_find($institutions, fn (array $entry): bool => $this->open($entry[0]));
        if ($known !== null) {
            $this->context->runWith(new RequestContext(tenantId: $known[0]), fn () => $this->sender->send($phone, $code, OtpPurpose::Login->value, $locale));
        }

        return $this->mode->guarded()
            ? new OtpIssued($challenge->id, $expires, self::RESEND_SECONDS)
            : new OtpIssued($challenge->id, $expires, 0, $known !== null ? $code : null);
    }

    /**
     * The accounts of the proven phone that `$audience`'s app may open. The code stays good for
     * choosing one of them.
     *
     * @return list<QuickAccount>
     */
    public function accounts(string $challengeId, string $code, ?Audience $audience): array
    {
        $phone = $this->prove($challengeId, $code, consume: false);
        $accounts = [];
        foreach ($this->directory($phone) as [$tenantId, $userId]) {
            if ($this->open($tenantId)) {
                $account = $this->auth->accountIn($tenantId, $userId, $audience);
                if ($account !== null) {
                    $accounts[] = $account;
                }
            }
        }

        return $accounts;
    }

    public function signIn(string $challengeId, string $code, string $tenantCode, string $userId, ?Audience $audience, DeviceInfo $device): TokenPair
    {
        $phone = $this->prove($challengeId, $code, consume: true);
        $tenantId = $this->tenancy->findTenantIdByCode($tenantCode) ?? throw new AuthenticationFailed;
        if (! in_array([$tenantId, $userId], $this->directory($phone), true)) {
            throw new AuthenticationFailed;
        }

        return $this->auth->loginProven($tenantCode, $userId, $audience, $device);
    }

    /**
     * A password for an account found by its phone alone, so nobody has to know a code of the institution. The first
     * institution whose account takes the password is opened; who has several chooses among them with a code instead.
     */
    public function withPassword(string $phone, #[SensitiveParameter] string $password, ?string $totpCode, DeviceInfo $device): TokenPair
    {
        $refused = null;
        foreach ($this->directory($phone) as [$tenantId]) {
            $code = $this->open($tenantId) ? $this->tenancy->tenantInfo($tenantId)?->code : null;
            if ($code === null) {
                continue;
            }
            try {
                return $this->auth->loginWithPassword($code, $phone, $password, $totpCode, $device)->of($code);
            } catch (AuthenticationFailed $e) {
                // "The second factor is missing" says more than "wrong password" of another institution.
                $refused = $refused === null || $refused->problemCode() === 'invalid-credentials' ? $e : $refused;
            }
        }
        if ($refused === null) {
            $this->auth->pretendPassword($password);
        }

        throw $refused ?? new AuthenticationFailed;
    }

    /** Counts the attempt first and in its own transaction, so wrong guesses stay counted. */
    private function prove(string $challengeId, string $code, bool $consume): string
    {
        $phone = TenantDB::transaction(function () use ($challengeId, $code, $consume): ?string {
            $now = CarbonImmutable::now();
            $challenge = PhoneChallenge::query()->whereKey($challengeId)->whereNull('consumed_at')
                ->where('expires_at', '>', $now)->where('attempts', '<', OtpChallenge::MAX_ATTEMPTS)->lockForUpdate()->first();
            if ($challenge === null) {
                return null;
            }
            $right = hash_equals($challenge->code_hash, AuthService::sha256($code));
            // A right code is not a guess.
            if ($right) {
                if ($consume) {
                    $challenge->consumed_at = $now;
                    $challenge->save();
                }

                return $challenge->phone_e164;
            }
            $challenge->attempts++;
            $challenge->save();

            return null;
        });

        return $phone ?? throw new AuthenticationFailed('otp-invalid', 'Invalid or expired code');
    }

    /**
     * Every (institution, account) with this phone, ordered as in Kotlin.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function directory(string $phone): array
    {
        return array_values(DirectoryLookup::byKey('identity_phone_directory', AuthService::sha256($phone))
            ->orderBy('tenant_id')->orderBy('user_id')->get(['tenant_id', 'user_id'])
            ->map(static fn (object $row): array => [(string) $row->tenant_id, (string) $row->user_id])->all());
    }

    private function open(string $tenantId): bool
    {
        $status = $this->tenancy->tenantInfo($tenantId)?->status;

        return $status !== null && ! in_array($status, ['SUSPENDED', 'ARCHIVED'], true);
    }
}
