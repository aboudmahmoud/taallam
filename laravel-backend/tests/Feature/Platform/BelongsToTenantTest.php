<?php

declare(strict_types=1);

use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Fixtures\Models\Widget;
use Tests\Support\Fakes\HeaderAuthenticator;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

const WT_A = '0190a4c2-0000-7000-8000-0000000000a1';
const WT_B = '0190a4c2-0000-7000-8000-0000000000b1';

function widgetIn(string $tenant, string $name): Widget
{
    $previous = resolve(TenantContext::class)->current();
    test()->actingInTenant($tenant);
    $widget = Widget::query()->create(['name' => $name]);
    test()->setContext($previous);

    return $widget;
}

it('stamps the tenant of the context on create', function (): void {
    $this->actingInTenant(WT_A);

    $widget = Widget::query()->create(['name' => 'pen']);

    expect($widget->tenant_id)->toBe(WT_A)
        ->and(Widget::query()->count())->toBe(1);
});

it('refuses to create a row of another tenant', function (): void {
    $this->actingInTenant(WT_A);

    expect(fn () => Widget::query()->create(['name' => 'pen', 'tenant_id' => WT_B]))->toThrow(CrossTenantWrite::class);
});

it('reads only rows of the current tenant', function (): void {
    $a = widgetIn(WT_A, 'a-pen');
    $b = widgetIn(WT_B, 'b-pen');

    $this->actingInTenant(WT_A);
    expect(Widget::query()->pluck('id')->all())->toBe([$a->id])
        ->and(Widget::query()->find($b->id))->toBeNull()
        ->and(Widget::query()->whereKey($b->id)->exists())->toBeFalse()
        ->and(fn () => Widget::query()->findOrFail($b->id))->toThrow(ModelNotFoundException::class);
});

it('updates and deletes only rows of the current tenant', function (): void {
    widgetIn(WT_A, 'a-pen');
    $b = widgetIn(WT_B, 'b-pen');

    $this->actingInTenant(WT_A);
    expect(Widget::query()->whereKey($b->id)->update(['name' => 'stolen']))->toBe(0)
        ->and(Widget::query()->whereKey($b->id)->delete())->toBe(0)
        ->and(Widget::query()->update(['name' => 'renamed']))->toBe(1);

    $this->actingInTenant(WT_B);
    expect(Widget::query()->sole()->name)->toBe('b-pen');
});

it('refuses to save or delete a loaded row of another tenant', function (): void {
    $b = widgetIn(WT_B, 'b-pen');

    $this->actingInTenant(WT_A);
    $b->name = 'stolen';
    expect(fn () => $b->save())->toThrow(CrossTenantWrite::class)
        ->and(fn () => $b->delete())->toThrow(CrossTenantWrite::class);
});

it('refuses to move a row to another tenant', function (): void {
    $a = widgetIn(WT_A, 'a-pen');

    $this->actingInTenant(WT_A);
    $a->tenant_id = WT_B;
    expect(fn () => $a->save())->toThrow(CrossTenantWrite::class);
});

it('fails closed without a tenant for reads and writes', function (): void {
    widgetIn(WT_A, 'a-pen');
    resolve(TenantContext::class)->clear();

    expect(fn () => Widget::query()->count())->toThrow(TenantContextMissing::class)
        ->and(fn () => Widget::query()->create(['name' => 'x']))->toThrow(TenantContextMissing::class)
        ->and(fn () => Widget::query()->insert(['id' => (string) Str::uuid(), 'name' => 'x']))->toThrow(TenantContextMissing::class);
});

it('stamps and guards bulk inserts and upserts', function (): void {
    $this->actingInTenant(WT_A);

    Widget::query()->insert([
        ['id' => (string) Str::uuid(), 'name' => 'one'],
        ['id' => (string) Str::uuid(), 'name' => 'two', 'tenant_id' => WT_A],
    ]);
    Widget::query()->upsert([['id' => (string) Str::uuid(), 'name' => 'three']], ['tenant_id', 'name'], ['name']);

    expect(Widget::query()->pluck('tenant_id')->unique()->all())->toBe([WT_A])
        ->and(Widget::query()->count())->toBe(3)
        ->and(fn () => Widget::query()->insert(['id' => (string) Str::uuid(), 'name' => 'x', 'tenant_id' => WT_B]))->toThrow(CrossTenantWrite::class)
        ->and(fn () => Widget::query()->upsert([['id' => (string) Str::uuid(), 'name' => 'y', 'tenant_id' => WT_B]], ['id']))->toThrow(CrossTenantWrite::class);
});

it('stamps and guards rows added through a TenantDB::table() builder', function (): void {
    $this->actingInTenant(WT_A);
    $table = fn (): Builder => TenantDB::table('test_widget');

    $table()->insert(['id' => (string) Str::uuid(), 'name' => 'one']);
    $table()->insertOrIgnore([['id' => (string) Str::uuid(), 'name' => 'two']]);
    $table()->upsert([['id' => (string) Str::uuid(), 'name' => 'three']], ['id'], ['name', 'tenant_id']);

    expect(Widget::query()->pluck('tenant_id')->unique()->all())->toBe([WT_A])
        ->and(Widget::query()->count())->toBe(3)
        // Its where tenant_id = A narrows reads only: a row naming B must not slip through an insert.
        ->and(fn () => $table()->insert(['id' => (string) Str::uuid(), 'name' => 'x', 'tenant_id' => WT_B]))->toThrow(CrossTenantWrite::class)
        ->and(fn () => $table()->upsert([['id' => (string) Str::uuid(), 'name' => 'y', 'tenant_id' => WT_B]], ['id'], ['name']))->toThrow(CrossTenantWrite::class)
        ->and(fn () => $table()->insertUsing(['id', 'name'], TenantDB::table('test_widget')->select(['id', 'name'])))->toThrow(CrossTenantWrite::class)
        ->and(Widget::query()->count())->toBe(3);
});

it('answers 404 for an id of another tenant', function (): void {
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);
    Route::middleware('api')->get('/api/v1/_test/widgets/{widget}', fn (Widget $widget): array => ['name' => $widget->name]);
    Route::middleware('api')->put('/api/v1/_test/widgets/{widget}', function (Widget $widget): array {
        $widget->update(['name' => 'changed']);

        return ['name' => $widget->name];
    });
    $a = widgetIn(WT_A, 'a-pen');
    $b = widgetIn(WT_B, 'b-pen');
    resolve(TenantContext::class)->clear();
    $asA = ['X-Test-User' => 'u-a', 'X-Test-Tenant' => WT_A];

    $this->getJson('/api/v1/_test/widgets/'.$a->id, $asA)->assertOk()->assertJson(['name' => 'a-pen']);
    $this->getJson('/api/v1/_test/widgets/'.$b->id, $asA)->assertNotFound();
    $this->putJson('/api/v1/_test/widgets/'.$b->id, [], $asA)->assertNotFound();

    $this->actingInTenant(WT_B);
    expect(Widget::query()->sole()->name)->toBe('b-pen');
});
