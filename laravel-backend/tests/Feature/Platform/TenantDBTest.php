<?php

declare(strict_types=1);

use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

const TDB_A = '0190a4c2-0000-7000-8000-0000000000a2';
const TDB_B = '0190a4c2-0000-7000-8000-0000000000b2';

it('filters every query by the tenant of the context', function (): void {
    $this->actingInTenant(TDB_A);
    TenantDB::insert('test_widget', [['id' => (string) Str::uuid(), 'name' => 'a1'], ['id' => (string) Str::uuid(), 'name' => 'a2']]);
    $this->actingInTenant(TDB_B);
    TenantDB::insert('test_widget', ['id' => (string) Str::uuid(), 'name' => 'b1']);

    expect(TenantDB::table('test_widget')->pluck('name')->all())->toBe(['b1'])
        ->and(TenantDB::table('test_widget', 'w')->where('w.name', 'a1')->count())->toBe(0)
        ->and(TenantDB::table('test_widget')->update(['name' => 'x']))->toBe(1);

    $this->actingInTenant(TDB_A);
    expect(TenantDB::table('test_widget')->orderBy('name')->pluck('name')->all())->toBe(['a1', 'a2']);
});

it('refuses rows of another tenant and works only with a tenant', function (): void {
    $this->actingInTenant(TDB_A);
    expect(fn (): bool => TenantDB::insert('test_widget', ['id' => (string) Str::uuid(), 'name' => 'x', 'tenant_id' => TDB_B]))->toThrow(CrossTenantWrite::class);

    resolve(TenantContext::class)->clear();
    expect(fn (): Builder => TenantDB::table('test_widget'))->toThrow(TenantContextMissing::class)
        ->and(fn (): bool => TenantDB::insert('test_widget', ['id' => (string) Str::uuid(), 'name' => 'y']))->toThrow(TenantContextMissing::class);
});

it('joins nested transactions inside a flat transaction and rolls the whole unit back', function (): void {
    $this->actingInTenant(TDB_A);
    $level = DB::transactionLevel();
    TenantDB::flatTransaction(function () use ($level): void {
        TenantDB::transaction(function () use ($level): void {
            expect(DB::transactionLevel())->toBe($level + 1);
            TenantDB::insert('test_widget', ['id' => (string) Str::uuid(), 'name' => 'kept']);
        });
    });
    expect(fn (): mixed => TenantDB::flatTransaction(function (): never {
        TenantDB::transaction(static fn (): bool => TenantDB::insert('test_widget', ['id' => (string) Str::uuid(), 'name' => 'inner']));
        throw new RuntimeException('row failed');
    }))->toThrow(RuntimeException::class);

    expect(TenantDB::table('test_widget')->pluck('name')->all())->toBe(['kept'])
        ->and(DB::transactionLevel())->toBe($level);
    // Outside a flat unit nested transactions are savepoints again.
    TenantDB::transaction(static fn (): mixed => TenantDB::transaction(static fn (): bool => expect(DB::transactionLevel())->toBe($level + 2) !== null));
});
