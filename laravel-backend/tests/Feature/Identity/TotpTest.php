<?php

declare(strict_types=1);

use App\Modules\Identity\Auth\Totp;
use App\Modules\Identity\Models\UserAccount;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('matches RFC 6238 test vectors (SHA-1, 6 digits, 30 s)', function (): void {
    // RFC 6238 appendix B secret "12345678901234567890" in base32; last 6 digits of the 8-digit values.
    $google = new Google2FA;
    $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    expect($google->oathTotp($secret, (int) floor(59 / 30)))->toBe('287082')
        ->and($google->oathTotp($secret, (int) floor(1111111109 / 30)))->toBe('081804')
        ->and($google->oathTotp($secret, (int) floor(20000000000 / 30)))->toBe('353130')
        ->and(strlen((new Totp)->generateSecret()))->toBe(32);
});

it('enrols TOTP, then asks for the second factor at every password sign-in', function (): void {
    $tenant = Provisioning::provision('mfa-alpha', '+201000000401');
    Provisioning::userWithPassword($tenant->id, 'mfa01', 'Very-Strong-Pass-1', 'Staff');
    $token = Provisioning::token(['grantType' => 'password', 'tenantCode' => 'mfa-alpha', 'login' => 'mfa01', 'password' => 'Very-Strong-Pass-1'])->json('accessToken');
    $auth = ['Authorization' => "Bearer {$token}"];

    $this->postJson('/api/v1/auth/mfa/totp/verify', ['code' => '123456'], $auth)->assertStatus(422)->assertJsonPath('code', 'mfa-not-started');
    $uri = $this->postJson('/api/v1/auth/mfa/totp', [], $auth)->assertOk()->json('otpauthUri');
    expect($uri)->toMatch('#^otpauth://totp/Ta%27allam%3Amfa01\\?secret=[A-Z2-7]{32}&issuer=Ta%27allam&digits=6&period=30$#');
    parse_str((string) parse_url((string) $uri, PHP_URL_QUERY), $query);
    $secret = $query['secret'];

    $user = Accounts::in($tenant->id, fn () => UserAccount::query()->where('login_code', 'mfa01')->firstOrFail());
    expect($user->totp_secret)->not->toContain($secret)->and($user->mfa_enabled)->toBeFalse();

    $this->postJson('/api/v1/auth/mfa/totp/verify', ['code' => '000000'], $auth)->assertStatus(422)->assertJsonPath('code', 'mfa-invalid');
    $this->postJson('/api/v1/auth/mfa/totp/verify', ['code' => (new Totp)->now($secret)], $auth)->assertNoContent();

    $login = ['grantType' => 'password', 'tenantCode' => 'mfa-alpha', 'login' => 'mfa01', 'password' => 'Very-Strong-Pass-1'];
    Provisioning::token($login)->assertStatus(401)->assertJsonPath('code', 'mfa-required');
    Provisioning::token($login + ['totpCode' => '000000'])->assertStatus(401)->assertJsonPath('code', 'mfa-invalid');
    $ok = Provisioning::token($login + ['totpCode' => (new Totp)->now($secret)])->assertOk();

    $claims = json_decode(base64_decode(strtr(explode('.', (string) $ok->json('accessToken'))[1], '-_', '+/')), true);
    expect($claims['amr'])->toBe(['pwd', 'otp']);
});

it('needs a signed-in user', function (): void {
    $this->postJson('/api/v1/auth/mfa/totp')->assertStatus(401);
});
