<?php

declare(strict_types=1);

namespace Tests\Support\Identity;

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Models\OtpPurpose;
use App\Modules\Identity\Users\IdentityService;
use App\Modules\Tenancy\Api\InstitutionType;
use App\Modules\Tenancy\Api\ProvisionTenant;
use App\Modules\Tenancy\Api\TenantInfo;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Outbox\OutboxRelay;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** Provisions institutions and signs in through the real endpoints (Kotlin `IntegrationTest` helpers). */
final class Provisioning
{
    /** Provisions the tenant and relays its event, so the owner account and system roles exist. */
    public static function provision(string $code, string $ownerPhone, InstitutionType $type = InstitutionType::School): TenantInfo
    {
        $tenant = resolve(TenancyApi::class)->provision(new ProvisionTenant(
            code: $code,
            name: ['ar' => "مدرسة {$code}", 'en' => "School {$code}"],
            institutionType: $type,
            ownerName: "Owner {$code}",
            ownerPhone: $ownerPhone,
            ownerEmail: null,
            firstBranchName: ['ar' => 'الفرع الرئيسي', 'en' => 'Main branch'],
        ));
        while (resolve(OutboxRelay::class)->relayOnce() > 0);

        return $tenant;
    }

    /** Creates an account with a password in the tenant; returns its id. */
    public static function userWithPassword(string $tenantId, string $login, string $password, string $name = 'User'): string
    {
        return Accounts::in($tenantId, static fn (): string => resolve(IdentityService::class)->ensureUser(new EnsureUser(
            displayName: $name, loginCode: $login, initialPassword: $password,
        )));
    }

    /**
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    public static function token(array $body): TestResponse
    {
        return test()->postJson('/api/v1/auth/token', $body);
    }

    /** Signs `$phone` in with a one-time code (Kotlin `loginOtp`); returns the access token. */
    public static function otpToken(string $tenantId, string $code, string $phone, CapturingOtpSender $otp): string
    {
        $issued = Accounts::in($tenantId, static fn () => resolve(AuthService::class)->issueOtp($phone, OtpPurpose::Login, 'ar'));

        return (string) self::token(['grantType' => 'otp', 'tenantCode' => $code, 'challengeId' => $issued->challengeId, 'code' => $otp->codes[$phone]])
            ->assertOk()->json('accessToken');
    }
}
