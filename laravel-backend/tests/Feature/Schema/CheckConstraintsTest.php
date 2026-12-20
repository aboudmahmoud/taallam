<?php

declare(strict_types=1);

use App\Platform\Database\Dialect;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;
use Tests\Support\Schema;

/*
| CHECK constraints (P02-T05, 04 §4.6): every PostgreSQL CHECK exists in MySQL under its
| table-prefixed name, every table accepts a valid row, and enum lists and the cross-column
| rules refuse what PostgreSQL refused. Foreign keys are off for these inserts.
*/

uses(RefreshDatabase::class);

beforeEach(fn () => DB::statement('SET FOREIGN_KEY_CHECKS = 0'));
afterEach(fn () => DB::statement('SET FOREIGN_KEY_CHECKS = 1'));

/** @param array<string, mixed> $values */
function sampleInsert(string $table, array $values = []): void
{
    $definition = Schema::flyway()[$table];
    $row = array_map(fn (mixed $v): mixed => is_array($v) && isset($v['__json__']) ? $v['__json__'] : $v, $definition['sample']);
    if (($definition['primaryKey'] ?? []) === ['id']) {
        $row['id'] = (string) Str::uuid7();
    }
    DB::table($table)->insert([...$row, ...$values]);
}

/** @return array<string, array{string}> */
/** The words of a CHECK violation: MySQL 'Check constraint `x` is violated', MariaDB 'CONSTRAINT `x` failed'. */
function checkViolated(): string
{
    return Dialect::isMariaDb() ? 'CONSTRAINT' : 'Check constraint';
}

function tablesWithRows(): array
{
    $tables = [];
    foreach (array_keys(Schema::flyway()) as $table) {
        $tables[$table] = [$table];
    }

    return $tables;
}

it('has every PostgreSQL CHECK', function (): void {
    $actual = array_map(
        fn (object $r): string => (string) ($r->name ?? ''),
        DB::select('select constraint_name as name from information_schema.check_constraints where constraint_schema = database()'),
    );
    $expected = [];
    $total = 0;
    foreach (Schema::flyway() as $table => $definition) {
        $total += count($definition['checks']);
        foreach ($definition['checks'] as $check) {
            if ($definition['handMade']) {
                // P01 tables name their checks by hand: compare the expressions there
                $clauses = DB::select(
                    'select c.check_clause as clause from information_schema.table_constraints t
                       join information_schema.check_constraints c on c.constraint_schema = t.constraint_schema and c.constraint_name = t.constraint_name
                      where t.table_schema = database() and t.table_name = ? and t.constraint_type = ?',
                    [$table, 'CHECK'],
                );
                // MariaDB stores a JSON column as LONGTEXT with a CHECK (json_valid(col)) of its own
                $clauses = array_filter($clauses, static fn (object $c): bool => ! str_starts_with((string) $c->clause, 'json_valid('));
                expect($clauses)->toHaveCount(count($definition['checks']), "{$table} checks");

                continue;
            }
            $expected[] = $check['name'];
        }
    }

    expect(array_values(array_diff($expected, $actual)))->toBe([])
        ->and($total)->toBe(175);
});

it('accepts a valid row in every table', function (string $table): void {
    sampleInsert($table);

    expect(DB::table($table)->count())->toBeGreaterThanOrEqual(1);
})->with(tablesWithRows());

it('refuses a value outside an enum list', function (string $table, string $column): void {
    expect(fn () => sampleInsert($table, [$column => 'NOT_A_VALUE']))->toThrow(QueryException::class, checkViolated());
})->with(function (): array {
    $cases = [];
    foreach (Schema::flyway() as $table => $definition) {
        foreach ($definition['checks'] as $check) {
            if (preg_match('/^([a-z_0-9]+) in \(/', $check['expression'], $m) === 1) {
                $cases["{$table}.{$m[1]}"] = [$table, $m[1]];
            }
        }
    }

    return $cases;
});

it('refuses rows that break the cross-column rules', function (string $table, array $values): void {
    expect(fn () => sampleInsert($table, $values))->toThrow(QueryException::class, checkViolated());
})->with([
    'year ends before it starts' => ['academic_academic_year', ['starts_on' => '2026-06-01', 'ends_on' => '2026-06-01']],
    'left two days before enrolling' => ['people_enrollment', ['enrolled_on' => '2026-06-03', 'left_on' => '2026-06-01']],
    'ledger entry both debit and credit' => ['finance_ledger_entry', ['debit_minor' => 5, 'credit_minor' => 5]],
    'paid plus discount over the total' => ['finance_invoice', ['total_minor' => 100, 'paid_minor' => 60, 'discount_minor' => 50]],
    'payroll period not YYYY-MM' => ['finance_payroll_run', ['period' => '2026-1']],
    'teaching assignment with both class and group' => ['curriculum_teaching_assignment', ['elective_group_id' => (string) Str::uuid7()]],
    'mark with a value and a special code' => ['grading_mark', ['value' => 5, 'special' => 'ABS']],
    'cash sale without a shift' => ['finance_counter_sale', ['method' => 'CASH', 'shift_id' => null]],
]);

it('accepts the edge of the enrollment rule (left the day before)', function (): void {
    sampleInsert('people_enrollment', ['enrolled_on' => '2026-06-02', 'left_on' => '2026-06-01']);

    expect(DB::table('people_enrollment')->count())->toBe(1);
});
