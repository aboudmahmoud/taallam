<?php

declare(strict_types=1);

use App\Platform\Audit\AuditTrail;
use App\Platform\Tenancy\Exceptions\SystemAccessDenied;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Fixtures\Callers\AllowedCaller;
use Tests\Fixtures\Callers\RogueCaller;
use Tests\Fixtures\Models\Widget;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

const SA_A = '0190a4c2-0000-7000-8000-0000000000a3';
const SA_B = '0190a4c2-0000-7000-8000-0000000000b3';

it('runs as system inside one tenant, audits it and restores the previous context', function (): void {
    $this->setContext(new RequestContext(SA_B, 'user-b', requestId: 'req-sys'));

    expect(resolve(AllowedCaller::class)->tenantAsSystem(SA_A))->toBe(SA_A)
        ->and(resolve(TenantContext::class)->tenantId())->toBe(SA_B);

    $row = DB::table('audit_audit_event')->sole();
    expect($row->tenant_id)->toBe(SA_A)
        ->and($row->action)->toBe('system.access')
        ->and($row->entity_id)->toBe(SA_A)
        ->and($row->request_id)->toBe('req-sys')
        ->and(json_decode((string) $row->after, true))->toEqual(['reason' => 'test sweep', 'caller' => AllowedCaller::class]);
});

it('gives the system actor every permission and a reason', function (): void {
    $seen = null;
    resolve(SystemAccess::class)->asSystem(SA_A, 'consumer', function () use (&$seen): void {
        $seen = resolve(TenantContext::class)->require();
    });

    expect($seen->permissions)->toBe(['*'])
        ->and($seen->systemReason)->toBe('consumer')
        ->and($seen->platform)->toBeFalse()
        ->and(resolve(TenantContext::class)->current())->toBeNull();
});

it('reads across tenants only on an explicit platform path, audited', function (): void {
    $this->actingInTenant(SA_A);
    Widget::query()->create(['name' => 'a']);
    $this->actingInTenant(SA_B);
    Widget::query()->create(['name' => 'b']);
    $this->setContext(null);

    $all = resolve(SystemAccess::class)->asPlatform('back office list', fn (): int => Widget::query()->count());

    expect($all)->toBe(2)
        ->and(resolve(AllowedCaller::class)->platformFlag())->toBeTrue()
        ->and(DB::table('audit_audit_event')->where('action', 'platform.access')->count())->toBe(2)
        ->and(DB::table('audit_audit_event')->where('action', 'platform.access')->value('tenant_id'))->toBe(AuditTrail::NO_TENANT);
});

it('lets the platform path write only rows that name their tenant (TenantScope::stamp)', function (): void {
    $this->setContext(null);
    $platform = resolve(SystemAccess::class);
    $widgets = fn (): array => Widget::query()->orderBy('name')->pluck('tenant_id', 'name')->all();

    $platform->asPlatform('seed two tenants', function (): void {
        Widget::query()->insert([['id' => (string) Str::uuid7(), 'name' => 'a', 'tenant_id' => SA_A], ['id' => (string) Str::uuid7(), 'name' => 'b', 'tenant_id' => SA_B]]);
        TenantDB::table('test_widget')->insert(['id' => (string) Str::uuid7(), 'name' => 'c', 'tenant_id' => SA_B]);
    });

    expect($platform->asPlatform('list', $widgets))->toBe(['a' => SA_A, 'b' => SA_B, 'c' => SA_B])
        // A row that does not say whose it is never gets one by default.
        ->and(fn () => $platform->asPlatform('no tenant', fn () => Widget::query()->insert(['id' => (string) Str::uuid7(), 'name' => 'x'])))->toThrow(TenantContextMissing::class)
        ->and(fn () => $platform->asPlatform('no tenant', fn () => TenantDB::table('test_widget')->insert([['id' => (string) Str::uuid7(), 'name' => 'y', 'tenant_id' => SA_A], ['id' => (string) Str::uuid7(), 'name' => 'z']])))->toThrow(TenantContextMissing::class)
        ->and($platform->asPlatform('list', $widgets))->toHaveCount(3)
        // Outside the platform path, no context means no write at all, even naming a tenant.
        ->and(fn () => TenantDB::table('test_widget')->insert(['id' => (string) Str::uuid7(), 'name' => 'w', 'tenant_id' => SA_A]))->toThrow(TenantContextMissing::class);
});

it('refuses every elevation from a class that is not allow-listed', function (string $method): void {
    $rogue = resolve(RogueCaller::class);

    expect(fn () => $rogue->{$method}(SA_A))->toThrow(SystemAccessDenied::class)
        ->and(resolve(TenantContext::class)->current())->toBeNull()
        ->and(DB::table('audit_audit_event')->count())->toBe(0);
})->with(['asSystem', 'asPlatform', 'setContext', 'runWith']);

it('allows only the platform with the default allow-list', function (): void {
    $context = resolve(TenantContext::class);

    expect(fn (): array => array_map(fn (string $t) => $context->set(new RequestContext($t)), [SA_A]))->not->toThrow(SystemAccessDenied::class);
    // (closures inside a test are allow-listed through P\Tests; the default allow-list is only the platform)
    config(['tenancy.system_callers' => ['App\\Platform\\']]);
    expect(fn () => $context->set(new RequestContext(SA_A)))->toThrow(SystemAccessDenied::class);
});

it('restores the context when the system work fails', function (): void {
    $this->setContext(new RequestContext(SA_B));

    expect(fn () => resolve(SystemAccess::class)->asSystem(SA_A, 'failing', fn (): never => throw new RuntimeException('x')))
        ->toThrow(RuntimeException::class)
        ->and(resolve(TenantContext::class)->tenantId())->toBe(SA_B);
});
