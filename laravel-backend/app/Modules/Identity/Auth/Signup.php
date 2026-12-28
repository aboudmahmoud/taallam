<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Models\Consent;
use App\Modules\Identity\Models\ConsentPurpose;
use App\Modules\Identity\Models\OtpPurpose;
use App\Platform\Audit\AuditTrail;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Sign-up steps other modules run in the context tenant (Kotlin `IdentitySignupService`): one-time codes, tokens for a user
 * just verified, and consents given by a guardian.
 */
final readonly class Signup
{
    public function __construct(private AuthService $auth, private AuditTrail $audit) {}

    public function sendOtp(string $destination, string $purpose, string $locale): string
    {
        return $this->auth->issueOtp($destination, self::purpose($purpose), $locale)->challengeId;
    }

    /**
     * Verifies and consumes a code; returns the destination it was sent to, or throws `otp-invalid`. A wrong code still
     * counts against the challenge: the attempt is committed before the failure is rethrown.
     */
    public function verifyOtp(string $challengeId, string $code, string $purpose): string
    {
        [$destination, $failed] = TenantDB::transaction(function () use ($challengeId, $code, $purpose): array {
            try {
                return [$this->auth->verifyOtp($challengeId, $code, self::purpose($purpose)), null];
            } catch (AuthenticationFailed $e) {
                return [null, $e];
            }
        });
        if ($failed instanceof AuthenticationFailed) {
            throw $failed;
        }

        return (string) $destination;
    }

    public function issueTokens(string $userId, ?string $deviceName, ?string $ip): TokenPair
    {
        return $this->auth->issueInTenant($userId, new DeviceInfo(null, $deviceName, $ip));
    }

    public function recordConsent(string $subjectUserId, string $grantedByUserId, string $purpose, string $policyVersion): string
    {
        $c = Consent::query()->create([
            'subject_user_id' => $subjectUserId, 'granted_by_user_id' => $grantedByUserId, 'purpose' => self::consent($purpose),
            'policy_version' => $policyVersion, 'granted_at' => CarbonImmutable::now(),
        ]);
        $this->audit->record('consent.granted', 'Consent', $c->id, after: ['subject' => $subjectUserId, 'grantedBy' => $grantedByUserId, 'purpose' => $purpose]);

        return $c->id;
    }

    public function hasConsent(string $subjectUserId, string $purpose): bool
    {
        return Consent::query()->where('subject_user_id', $subjectUserId)->where('purpose', self::consent($purpose))->whereNull('revoked_at')->exists();
    }

    private static function purpose(string $purpose): OtpPurpose
    {
        return OtpPurpose::tryFrom($purpose) ?? throw new InvalidArgumentException("Unknown OTP purpose {$purpose}");
    }

    private static function consent(string $purpose): ConsentPurpose
    {
        return ConsentPurpose::tryFrom($purpose) ?? throw new InvalidArgumentException("Unknown consent purpose {$purpose}");
    }
}
