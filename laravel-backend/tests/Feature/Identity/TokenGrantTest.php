<?php

declare(strict_types=1);

use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Auth\PasswordHasher;
use App\Modules\Identity\Models\OtpPurpose;
use App\Modules\Identity\Models\RefreshToken;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Models\UserSession;
use App\Modules\Identity\Users\SystemRoles;
use App\Platform\RunMode;
use Illuminate\Support\Facades\DB;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

/** @return array{0: string, 1: string} access and refresh token after an OTP sign-in */
function loginByOtp(string $tenantId, string $code, string $phone): array
{
    $issued = Accounts::in($tenantId, fn () => resolve(AuthService::class)->issueOtp($phone, OtpPurpose::Login, 'ar'));
    $res = Provisioning::token(['grantType' => 'otp', 'tenantCode' => $code, 'challengeId' => $issued->challengeId, 'code' => test()->otp->codes[$phone]]);
    $res->assertOk();

    return [$res->json('accessToken'), $res->json('refreshToken')];
}

it('provisions the owner with the system roles, who signs in by code and sees everything', function (): void {
    $tenant = Provisioning::provision('auth-alpha', '+201000000201');
    $roles = Accounts::in($tenant->id, fn () => Role::query()->orderBy('role_key')->pluck('role_key')->all());
    expect($roles)->toEqualCanonicalizing(array_keys(SystemRoles::all()));

    [$token] = loginByOtp($tenant->id, 'auth-alpha', '+201000000201');
    $me = $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertOk();

    expect($me->json('user.displayName'))->toBe('Owner auth-alpha')
        ->and($me->json('permissions'))->toContain('*')
        ->and(array_column($me->json('contexts'), 'roleKey'))->toBe(['owner'])
        ->and($me->json('activeContext.roleKey'))->toBe('owner')
        ->and($me->json('tenant.tenantCode'))->toBe('auth-alpha')
        ->and($me->json('features'))->toBeArray();
});

it('rotates refresh tokens and revokes the session when an old one is used again', function (): void {
    $tenant = Provisioning::provision('auth-delta', '+201000000204');
    [, $refresh1] = loginByOtp($tenant->id, 'auth-delta', '+201000000204');

    $r2 = Provisioning::token(['grantType' => 'refresh_token', 'tenantCode' => 'auth-delta', 'refreshToken' => $refresh1])->assertOk();
    $refresh2 = $r2->json('refreshToken');
    expect($refresh2)->not->toBe($refresh1)
        ->and(Accounts::in($tenant->id, fn () => RefreshToken::query()->distinct()->count('family_id')))->toBe(1);

    Provisioning::token(['grantType' => 'refresh_token', 'tenantCode' => 'auth-delta', 'refreshToken' => $refresh1])
        ->assertStatus(401)->assertJsonPath('code', 'invalid-grant');
    Provisioning::token(['grantType' => 'refresh_token', 'tenantCode' => 'auth-delta', 'refreshToken' => $refresh2])->assertStatus(401);
    $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$r2->json('accessToken')])->assertStatus(401);
});

it('stores refresh tokens and codes as SHA-256 hex only', function (): void {
    $tenant = Provisioning::provision('auth-hash', '+201000000210');
    [, $refresh] = loginByOtp($tenant->id, 'auth-hash', '+201000000210');

    $row = DB::table('identity_refresh_token')->where('tenant_id', $tenant->id)->first();
    $otp = DB::table('identity_otp_challenge')->where('tenant_id', $tenant->id)->first();
    expect($row->token_hash)->toBe(hash('sha256', $refresh))
        ->and($otp->code_hash)->toBe(hash('sha256', $this->otp->codes['+201000000210']))
        ->and($otp->consumed_at)->not->toBeNull();
});

it('ends the session on logout, so the access token stops working at once', function (): void {
    $tenant = Provisioning::provision('auth-eps', '+201000000205');
    [$token] = loginByOtp($tenant->id, 'auth-eps', '+201000000205');

    $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer {$token}"])->assertNoContent();
    $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer {$token}"])->assertStatus(401);
    $this->postJson('/api/v1/auth/logout')->assertStatus(401);
});

it('signs in with a password and locks the account after five failures', function (): void {
    $tenant = Provisioning::provision('auth-zeta', '+201000000206');
    Provisioning::userWithPassword($tenant->id, 'acc01', 'Very-Strong-Pass-1', 'Accountant');

    $ok = Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-zeta', 'login' => 'acc01', 'password' => 'Very-Strong-Pass-1'])->assertOk();
    expect(array_keys($ok->json()))->toBe(['accessToken', 'refreshToken', 'expiresIn', 'tokenType', 'activeAssignmentId', 'mfaEnrollmentRequired'])
        ->and($ok->json('tokenType'))->toBe('Bearer')
        ->and($ok->json('expiresIn'))->toBe(600);

    for ($i = 0; $i < 5; $i++) {
        Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-zeta', 'login' => 'acc01', 'password' => 'wrong-password'])
            ->assertStatus(401)->assertJsonPath('code', $i < 5 ? 'invalid-credentials' : 'account-locked');
    }
    Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-zeta', 'login' => 'acc01', 'password' => 'Very-Strong-Pass-1'])
        ->assertStatus(401)->assertJsonPath('code', 'account-locked');
});

it('does not lock accounts outside production', function (): void {
    app()->instance(RunMode::class, RunMode::Beta);
    $tenant = Provisioning::provision('auth-beta-mode', '+201000000211');
    Provisioning::userWithPassword($tenant->id, 'acc02', 'Very-Strong-Pass-1');
    for ($i = 0; $i < 6; $i++) {
        Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-beta-mode', 'login' => 'acc02', 'password' => 'nope'])->assertStatus(401);
    }
    Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-beta-mode', 'login' => 'acc02', 'password' => 'Very-Strong-Pass-1'])->assertOk();
});

it('answers an unknown login, an unknown tenant and a wrong password alike', function (): void {
    $tenant = Provisioning::provision('auth-same', '+201000000212');
    Provisioning::userWithPassword($tenant->id, 'acc03', 'Very-Strong-Pass-1');

    $bodies = array_map(fn (array $b) => Provisioning::token($b + ['grantType' => 'password'])->assertStatus(401)->json(), [
        ['tenantCode' => 'auth-same', 'login' => 'nobody', 'password' => 'Very-Strong-Pass-1'],
        ['tenantCode' => 'no-such-school', 'login' => 'acc03', 'password' => 'Very-Strong-Pass-1'],
        ['tenantCode' => 'auth-same', 'login' => 'acc03', 'password' => 'wrong-password'],
    ]);
    foreach ($bodies as $body) {
        expect($body['code'])->toBe('invalid-credentials')->and($body['detail'])->toBe($bodies[0]['detail']);
    }
});

it('refuses a suspended institution', function (): void {
    $tenant = Provisioning::provision('auth-susp', '+201000000213');
    Provisioning::userWithPassword($tenant->id, 'acc04', 'Very-Strong-Pass-1');
    DB::table('tenancy_tenant')->where('id', $tenant->id)->update(['status' => 'SUSPENDED']);

    Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-susp', 'login' => 'acc04', 'password' => 'Very-Strong-Pass-1'])
        ->assertStatus(401)->assertJsonPath('code', 'tenant-suspended');
});

it('verifies Argon2id hashes written by Spring Security', function (): void {
    // Spring's Argon2PasswordEncoder.defaultsForSpringSecurity_v5_8 output for "Very-Strong-Pass-1".
    $hasher = new PasswordHasher;
    $hash = $hasher->hash('Very-Strong-Pass-1');
    expect($hash)->toStartWith('$argon2id$v=19$m=16384,t=2,p=1$')
        ->and($hasher->verify('Very-Strong-Pass-1', $hash))->toBeTrue()
        ->and($hasher->verify('other', $hash))->toBeFalse()
        ->and($hasher->verify('x', null))->toBeFalse()
        ->and($hasher->verify('secret', password_hash('secret', PASSWORD_BCRYPT)))->toBeTrue();
});

it('changes the password, with the current one and the policy', function (): void {
    $tenant = Provisioning::provision('auth-pw', '+201000000214');
    Provisioning::userWithPassword($tenant->id, 'acc05', 'Very-Strong-Pass-1');
    $token = Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-pw', 'login' => 'acc05', 'password' => 'Very-Strong-Pass-1'])->json('accessToken');
    $auth = ['Authorization' => "Bearer {$token}"];

    $this->postJson('/api/v1/auth/password/change', ['currentPassword' => 'wrong', 'newPassword' => 'Another-Strong-1'], $auth)->assertStatus(401);
    $this->postJson('/api/v1/auth/password/change', ['currentPassword' => 'Very-Strong-Pass-1', 'newPassword' => 'short'], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'weak-password');
    $this->postJson('/api/v1/auth/password/change', ['currentPassword' => 'Very-Strong-Pass-1', 'newPassword' => 'Another-Strong-1'], $auth)->assertNoContent();

    Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-pw', 'login' => 'acc05', 'password' => 'Another-Strong-1'])->assertOk();
});

it('asks staff whose role needs it to enrol two-factor sign-in', function (): void {
    $tenant = Provisioning::provision('auth-mfa', '+201000000215');
    $owner = Accounts::in($tenant->id, fn () => UserAccount::query()->firstOrFail());
    Accounts::in($tenant->id, function () use ($owner): void {
        $owner->password_hash = (new PasswordHasher)->hash('Very-Strong-Pass-1');
        $owner->save();
    });

    Provisioning::token(['grantType' => 'password', 'tenantCode' => 'auth-mfa', 'login' => '+201000000215', 'password' => 'Very-Strong-Pass-1'])
        ->assertOk()->assertJsonPath('mfaEnrollmentRequired', true);
});

it('opens stage accounts without credentials only in the stage mode', function (): void {
    $tenant = Provisioning::provision('demo-school', '+201000000216');
    $owner = Accounts::in($tenant->id, fn () => UserAccount::query()->firstOrFail());

    Provisioning::token(['grantType' => 'quick', 'tenantCode' => 'demo-school', 'userId' => $owner->id])->assertStatus(401);

    app()->instance(RunMode::class, RunMode::Stage);
    config(['taallam.stage.tenants' => ['demo-school']]);
    $res = Provisioning::token(['grantType' => 'quick', 'tenantCode' => 'demo-school', 'userId' => $owner->id])->assertOk();
    expect(Accounts::in($tenant->id, fn () => UserSession::query()->count()))->toBe(1)
        ->and($res->json('mfaEnrollmentRequired'))->toBeFalse();
});

it('validates the grant type', function (): void {
    Provisioning::token(['grantType' => 'magic', 'tenantCode' => 'x'])->assertStatus(422);
});
