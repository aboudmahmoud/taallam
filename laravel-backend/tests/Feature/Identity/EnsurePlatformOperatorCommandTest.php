<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;

/*
| platform:ensure-operator: the platform tenant and its operator, made without the outbox worker
| (a server with no cron yet, or a failed delivery). Idempotent; the later delivery adds nothing.
*/

uses(RefreshDatabase::class);

$owners = static fn (string $phone): int => DB::table('identity_role_assignment as a')
    ->join('identity_role as r', 'r.id', '=', 'a.role_id')
    ->join('identity_user_account as u', 'u.id', '=', 'a.user_id')
    ->where('u.phone_e164', $phone)->where('r.role_key', 'owner')->count();

it('creates the platform tenant and the operator with the owner role, once', function () use ($owners): void {
    $this->artisan('platform:ensure-operator', ['--phone' => '01000000901', '--name' => 'Operator'])
        ->expectsOutputToContain('Created the platform institution')
        ->expectsOutputToContain('Created the operator account for +201000000901')
        ->assertSuccessful();
    $this->artisan('platform:ensure-operator', ['--phone' => '+201000000901'])
        ->expectsOutputToContain('already exists')
        ->assertSuccessful();

    $tenant = DB::table('tenancy_tenant')->where('code', 'taallam-platform')->first();
    expect($tenant->status)->toBe('ACTIVE')
        ->and(DB::table('identity_user_account')->where('tenant_id', $tenant->id)->where('phone_e164', '+201000000901')->count())->toBe(1)
        ->and($owners('+201000000901'))->toBe(1)
        ->and(DB::table('identity_phone_directory')->where('tenant_id', $tenant->id)->where('phone_hash', hash('sha256', '+201000000901'))->count())->toBe(1)
        ->and(DB::table('audit_audit_event')->where('tenant_id', $tenant->id)->where('action', 'platform.operator-ensured-by-console')->count())->toBe(2);

    $this->artisan('platform:ensure-operator', ['--phone' => '01000000902'])->expectsOutputToContain('Created the operator account')->assertSuccessful();
    expect(DB::table('tenancy_tenant')->where('code', 'taallam-platform')->count())->toBe(1)->and($owners('+201000000902'))->toBe(1);
});

it('refuses a phone that is not a mobile number', function (): void {
    $this->artisan('platform:ensure-operator', ['--phone' => '12345'])->expectsOutputToContain('Egyptian mobile')->assertFailed();
    expect(DB::table('tenancy_tenant')->where('code', 'taallam-platform')->count())->toBe(0);
});
