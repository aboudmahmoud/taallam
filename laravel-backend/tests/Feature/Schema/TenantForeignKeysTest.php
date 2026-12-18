<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;
use Tests\Support\Schema;

/*
| Tenant-consistent foreign keys (P02-T04, 04 §4.1, layer L4 of 03 §5): a reference between
| two tenant rows is (tenant_id, x) → parent (tenant_id, id), so the database itself refuses
| a child that points at another tenant's row, as RLS made cross-tenant joins impossible.
*/

uses(RefreshDatabase::class);

const FK_TENANT_A = '0190a4c2-0000-7000-8000-0000000002a1';
const FK_TENANT_B = '0190a4c2-0000-7000-8000-0000000002b1';

it('makes every reference between tenant rows carry the tenant', function (): void {
    $wrong = [];
    $count = 0;
    foreach (Schema::flyway() as $table => $definition) {
        $actual = Schema::foreignKeys($table);
        foreach ($definition['foreignKeys'] as $fk) {
            if (! $fk['tenantConsistent']) {
                continue;
            }
            $count++;
            $match = array_filter($actual, fn (array $m): bool => $m['references'] === $fk['references']
                && $m['columns'] === ['tenant_id', ...$fk['columns']] && $m['referencedColumns'] === ['tenant_id', 'id']);
            if ($match === []) {
                $wrong[] = "{$table} (".implode(', ', $fk['columns']).") → {$fk['references']}";
            }
        }
    }

    expect($wrong)->toBe([])->and($count)->toBe(123);
});

/** @param array<string, mixed> $values */
function insertRow(string $table, array $values): void
{
    $sample = array_map(
        fn (mixed $v): mixed => is_array($v) && isset($v['__json__']) ? $v['__json__'] : $v,
        Schema::flyway()[$table]['sample'],
    );
    DB::table($table)->insert([...$sample, ...$values]);
}

function academicYear(string $tenant): string
{
    $id = (string) Str::uuid7();
    DB::statement('SET FOREIGN_KEY_CHECKS = 0'); // the year's own branch is not under test
    try {
        insertRow('academic_academic_year', ['id' => $id, 'tenant_id' => $tenant, 'branch_id' => (string) Str::uuid7()]);
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    return $id;
}

it('refuses a child row that points at another tenant\'s parent', function (): void {
    $yearA = academicYear(FK_TENANT_A);

    insertRow('academic_term', ['id' => (string) Str::uuid7(), 'tenant_id' => FK_TENANT_A, 'academic_year_id' => $yearA]);

    expect(fn () => insertRow('academic_term', ['id' => (string) Str::uuid7(), 'tenant_id' => FK_TENANT_B, 'academic_year_id' => $yearA]))
        ->toThrow(QueryException::class, 'a foreign key constraint fails');
});

it('refuses moving a child to another tenant, and moving a parent away from its children', function (): void {
    $yearA = academicYear(FK_TENANT_A);
    $term = (string) Str::uuid7();
    insertRow('academic_term', ['id' => $term, 'tenant_id' => FK_TENANT_A, 'academic_year_id' => $yearA]);

    expect(fn () => DB::table('academic_term')->where('id', $term)->update(['tenant_id' => FK_TENANT_B]))
        ->toThrow(QueryException::class, 'a foreign key constraint fails')
        ->and(fn () => DB::table('academic_academic_year')->where('id', $yearA)->update(['tenant_id' => FK_TENANT_B]))
        ->toThrow(QueryException::class, 'a foreign key constraint fails');
});
