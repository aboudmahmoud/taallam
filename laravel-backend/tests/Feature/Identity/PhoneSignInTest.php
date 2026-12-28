<?php

declare(strict_types=1);

use App\Modules\Identity\Api\EnsureUser;
use App\Modules\Identity\Api\ScopeType;
use App\Modules\Identity\Models\UserAccount;
use App\Modules\Identity\Users\IdentityService;
use App\Platform\Tenancy\DirectoryLookup;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Identity\Accounts;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

function ask(string $phone): TestResponse
{
    return test()->postJson('/api/v1/auth/phone/request', ['phone' => $phone]);
}

function phoneAccounts(string $challenge, string $code, ?string $audience = null): TestResponse
{
    return test()->postJson('/api/v1/auth/phone/accounts', ['challengeId' => $challenge, 'code' => $code, 'audience' => $audience]);
}

function openAccount(string $challenge, string $code, string $tenant, string $user, ?string $audience = null): TestResponse
{
    return Provisioning::token(['grantType' => 'phone', 'tenantCode' => $tenant, 'challengeId' => $challenge, 'code' => $code, 'userId' => $user, 'audience' => $audience]);
}

/** An account with the phone and the given system roles (a parent's scope is their children). */
function personWithRoles(string $tenantId, string $name, string $phone, string ...$roles): string
{
    return Accounts::in($tenantId, function () use ($name, $phone, $roles): string {
        $identity = resolve(IdentityService::class);
        $id = $identity->ensureUser(new EnsureUser(displayName: $name, phone: $phone));
        foreach ($roles as $role) {
            $identity->grantSystemRole($id, $role, $role === 'parent' ? ScopeType::Children : ScopeType::Tenant, null);
        }

        return $id;
    });
}

function directoryRows(string $phone): int
{
    return DirectoryLookup::byKey('identity_phone_directory', hash('sha256', $phone))->count();
}

it('lists the accounts of a proven phone over every institution and opens one in the role of the app', function (): void {
    $phone = '+201000000811';
    $a = Provisioning::provision('phone-a', '+201000000801');
    $b = Provisioning::provision('phone-b', '+201000000802');
    $teacherAndParent = personWithRoles($a->id, 'Mona', $phone, 'teacher', 'parent');
    $parent = personWithRoles($b->id, 'Mona B', $phone, 'parent');
    personWithRoles($b->id, 'Someone else', '+201000000812', 'parent');

    $asked = ask($phone)->assertStatus(202);
    $code = $this->otp->codes[$phone];
    expect($asked->getContent())->not->toContain($code);
    $challenge = $asked->json('challengeId');

    $found = phoneAccounts($challenge, $code, 'PARENT')->assertOk()->json('accounts');
    expect(array_map(fn (array $x): array => [$x['tenantCode'], $x['userId']], $found))->toEqualCanonicalizing([['phone-a', $teacherAndParent], ['phone-b', $parent]])
        ->and(array_unique(array_column($found, 'roleKey')))->toBe(['parent'])
        ->and(phoneAccounts($challenge, $code, 'STUDENT')->json('accounts'))->toBe([]);

    $session = openAccount($challenge, $code, 'phone-a', $teacherAndParent, 'PARENT')->assertOk();
    $me = $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$session->json('accessToken')])->assertOk();
    expect($me->json('activeContext.roleKey'))->toBe('parent')->and($me->json('tenant.tenantCode'))->toBe('phone-a');
    // The code opens one account, once.
    openAccount($challenge, $code, 'phone-b', $parent, 'PARENT')->assertStatus(401);
});

it('opens the account of a phone with its password, without naming the institution', function (): void {
    $phone = '+201000000851';
    Provisioning::provision('phone-pw-a', '+201000000852');
    $b = Provisioning::provision('phone-pw-b', '+201000000853');
    Accounts::in($b->id, static fn (): string => resolve(IdentityService::class)->ensureUser(new EnsureUser(displayName: 'Hala', phone: $phone, initialPassword: 'Right-pass-123')));
    $try = static fn (string $login, string $password): TestResponse => Provisioning::token(['grantType' => 'password', 'login' => $login, 'password' => $password]);

    $session = $this->assertMatchesOpenApi($try($phone, 'Right-pass-123'))->assertOk()->assertJsonPath('tenantCode', 'phone-pw-b');
    $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$session->json('accessToken')])->assertOk()->assertJsonPath('tenant.tenantCode', 'phone-pw-b');
    // A wrong password and a number nobody has get the same answer.
    $wrong = $try($phone, 'Wrong-pass-123')->assertStatus(401);
    $nobody = $try('+201000000859', 'Right-pass-123')->assertStatus(401);
    expect([$wrong->json('code'), $wrong->json('detail')])->toBe([$nobody->json('code'), $nobody->json('detail')]);
    // The other grants still need the institution.
    Provisioning::token(['grantType' => 'refresh_token', 'refreshToken' => 'x'])->assertStatus(422);
});

it('answers an unknown number like a known one, and wrong guesses run out', function (): void {
    $phone = '+201000000821';
    Provisioning::provision('phone-c', $phone);
    $unknown = ask('+201000000829')->assertStatus(202);
    expect($this->otp->codes)->not->toHaveKey('+201000000829')
        ->and(array_keys($unknown->json()))->toBe(array_keys(ask($phone)->json()));

    $challenge = ask($phone)->json('challengeId');
    $code = $this->otp->codes[$phone];
    // A phone's own code does not open another person's account.
    $owner = phoneAccounts($challenge, $code)->json('accounts.0.userId');
    Provisioning::provision('phone-d', '+201000000822');
    openAccount($challenge, $code, 'phone-d', $owner)->assertStatus(401);

    $next = ask($phone)->json('challengeId');
    $right = $this->otp->codes[$phone];
    $wrong = $right === '111111' ? '222222' : '111111';
    for ($i = 0; $i < 5; $i++) {
        phoneAccounts($next, $wrong)->assertStatus(401)->assertJsonPath('code', 'otp-invalid');
    }
    phoneAccounts($next, $right)->assertStatus(401);
    ask($phone);
    ask($phone);
    expect(ask($phone)->assertStatus(422)->json('code'))->toBe('rate-limited');
});

it('keeps the directory in step with the accounts, by SHA-256 of the phone', function (): void {
    $tenant = Provisioning::provision('phone-e', '+201000000831');
    expect(directoryRows('+201000000831'))->toBe(1)->and(directoryRows('+201000000839'))->toBe(0);

    $owner = Accounts::in($tenant->id, fn () => UserAccount::query()->firstOrFail());
    Accounts::in($tenant->id, function () use ($owner): void {
        $owner->phone_e164 = '+201000000839';
        $owner->save();
    });
    expect(directoryRows('+201000000831'))->toBe(0)->and(directoryRows('+201000000839'))->toBe(1);

    Accounts::in($tenant->id, fn () => $owner->delete());
    expect(directoryRows('+201000000839'))->toBe(0);
});

it('does not offer the accounts of a suspended institution', function (): void {
    $phone = '+201000000841';
    $tenant = Provisioning::provision('phone-f', '+201000000840');
    personWithRoles($tenant->id, 'Parent', $phone, 'parent');
    DB::table('tenancy_tenant')->where('id', $tenant->id)->update(['status' => 'SUSPENDED']);

    $challenge = ask($phone)->assertStatus(202)->json('challengeId');
    expect($this->otp->codes)->not->toHaveKey($phone);
});

it('only reads allow-listed directories, one key at a time', function (): void {
    expect(fn (): Builder => DirectoryLookup::byKey('identity_user_account', 'x'))->toThrow(InvalidArgumentException::class);
});
