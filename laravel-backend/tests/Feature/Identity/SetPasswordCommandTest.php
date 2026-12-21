<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

/*
| identity:set-password: the server owner gives an account a password where no SMS provider
| sends the sign-in codes yet. Asked twice, hidden, audited.
*/

uses(RefreshDatabase::class);

const SETPW = 'Server-Side-Pass-42';

it('sets the password of the account with the phone, which then signs in with it', function (): void {
    $tenant = Provisioning::provision('setpw-alpha', '+201000000801');

    $this->artisan('identity:set-password', ['tenant' => 'SETPW-ALPHA', 'phone' => '01000000801'])
        ->expectsQuestion('New password (at least 10 characters)', SETPW)
        ->expectsQuestion('The same password again', SETPW)
        ->expectsOutputToContain('Password set for +201000000801')
        ->doesntExpectOutputToContain(SETPW)
        ->assertSuccessful();

    Provisioning::token(['grantType' => 'password', 'tenantCode' => 'setpw-alpha', 'login' => '+201000000801', 'password' => SETPW])->assertOk();
    expect(DB::table('audit_audit_event')->where('tenant_id', $tenant->id)->where('action', 'auth.password-set-by-console')->count())->toBe(1)
        ->and(DB::table('audit_audit_event')->where('tenant_id', $tenant->id)->where('action', 'like', '%password%')->pluck('after')->implode(' '))->not->toContain(SETPW);
});

it('changes nothing when the passwords differ, the password is weak, or the institution or phone is unknown', function (): void {
    Provisioning::provision('setpw-beta', '+201000000802');
    $hash = fn (): mixed => DB::table('identity_user_account')->where('phone_e164', '+201000000802')->value('password_hash');
    $before = $hash();
    $run = fn (string $tenant, string $phone, string $first, string $second) => $this->artisan('identity:set-password', ['tenant' => $tenant, 'phone' => $phone])
        ->expectsQuestion('New password (at least 10 characters)', $first)
        ->expectsQuestion('The same password again', $second);

    $run('setpw-beta', '+201000000802', SETPW, SETPW.'x')->expectsOutputToContain('differ')->assertFailed();
    $run('setpw-beta', '+201000000802', 'short', 'short')->expectsOutputToContain('at least 10')->assertFailed();
    $run('no-such-school', '+201000000802', SETPW, SETPW)->expectsOutputToContain('No institution')->assertFailed();
    $run('setpw-beta', '+201000000899', SETPW, SETPW)->expectsOutputToContain('No account')->assertFailed();
    $this->artisan('identity:set-password', ['tenant' => 'setpw-beta', 'phone' => '12345'])->expectsOutputToContain('Egyptian mobile')->assertFailed();

    expect($hash())->toBe($before);
});
