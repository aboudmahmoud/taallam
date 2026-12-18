<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RefreshDatabase;
use Tests\Support\Schema;

/*
| Partial and expression UNIQUE indexes (P02-T03, 04 §4.3): for each of them, two rows with
| the same key inside the PostgreSQL predicate collide on that very index, and a row outside
| the predicate does not. Coalesced key parts treat NULLs as equal, as PostgreSQL's
| coalesce() did. Foreign keys are off for these inserts; CHECKs stay on.
*/

uses(RefreshDatabase::class);

/** @return array<string, array{string, array<string, mixed>}> */
function emulatedIndexes(): array
{
    $cases = [];
    foreach (Schema::flyway() as $table => $definition) {
        foreach ($definition['emulated'] as $case) {
            $cases["{$table}.{$case['index']}"] = [$table, $case];
        }
    }

    return $cases;
}

beforeEach(fn () => DB::statement('SET FOREIGN_KEY_CHECKS = 0'));
afterEach(fn () => DB::statement('SET FOREIGN_KEY_CHECKS = 1'));

/**
 * Inserts the sample row of `$table` with `$values` over it; `{"__any__": true}` keeps the value
 * already there or makes one. Returns null, or the index a duplicate key hit.
 *
 * @param  array<string, mixed>  ...$layers
 */
function insertSample(string $table, array ...$layers): ?string
{
    static $serial = 0;
    $serial++;
    $definition = Schema::flyway()[$table];
    $columns = Schema::columns($table);
    $row = [];
    foreach ([$definition['sample'], otherUniqueValues($table, $layers, $serial), ...$layers] as $layer) {
        foreach ($layer as $column => $value) {
            if (is_array($value) && isset($value['__any__'])) {
                $value = $row[$column] ?? anyValue($columns[$column]->data_type);
            }
            $row[$column] = is_array($value) && isset($value['__json__']) ? $value['__json__'] : $value;
        }
    }
    if (($definition['primaryKey'] ?? []) === ['id']) {
        $row['id'] = (string) Str::uuid7();
    }
    $row = keepCrossColumnChecks($table, $row, array_merge(...array_map(array_keys(...), $layers)));

    try {
        DB::table($table)->insert($row);

        return null;
    } catch (QueryException $e) {
        if (($e->errorInfo[1] ?? null) !== 1062) {
            throw $e;
        }

        return preg_match("/for key '(?:[^.']+\\.)?([^']+)'/", $e->getMessage(), $m) === 1 ? $m[1] : '?';
    }
}

/**
 * Fresh values for the columns of the table's other unique keys, so that only the index
 * under test can make two sample rows collide.
 *
 * @param  list<array<string, mixed>>  $layers
 * @return array<string, mixed>
 */
function otherUniqueValues(string $table, array $layers, int $serial): array
{
    $protected = ['tenant_id' => true, ...checkedColumns($table)];
    foreach ($layers as $layer) {
        $protected += array_fill_keys(array_keys($layer), true);
    }
    $columns = Schema::columns($table);
    $sample = Schema::flyway()[$table]['sample'];
    $values = [];
    foreach (Schema::indexes($table) as $index) {
        if (! $index['unique']) {
            continue;
        }
        foreach ($index['columns'] as $column) {
            if ($column === null || isset($protected[$column]) || ! array_key_exists($column, $sample) || str_contains($columns[$column]->extra, 'GENERATED')) {
                continue;
            }
            $values[$column] = match ($columns[$column]->data_type) {
                'char' => (string) Str::uuid7(),
                'varchar' => $sample[$column].'-'.$serial,
                'int', 'bigint', 'smallint' => (int) $sample[$column] + $serial,
                default => $sample[$column],
            };
        }
    }

    return $values;
}

/**
 * Adjusts the columns the case did not set so that the row still meets the table's
 * cross-column CHECKs: exactly one of `(a is null) <> (b is null)`, and
 * `(x = 'V') = (c is null)`.
 *
 * @param  array<string, mixed>  $row
 * @param  list<string>  $set  columns the case sets
 * @return array<string, mixed>
 */
function keepCrossColumnChecks(string $table, array $row, array $set): array
{
    $checks = array_column(Schema::flyway()[$table]['checks'], 'expression');
    foreach ($checks as $check) {
        if (preg_match('/^\(([a-z_0-9]+) is null\) <> \(([a-z_0-9]+) is null\)$/', $check, $m) === 1) {
            [, $a, $b] = $m;
            if (($row[$a] ?? null) !== null && ($row[$b] ?? null) !== null) {
                $row[in_array($a, $set, true) ? $b : $a] = null;
            } elseif (($row[$a] ?? null) === null && ($row[$b] ?? null) === null) {
                $row[in_array($a, $set, true) ? $b : $a] = (string) Str::uuid7();
            }
        }
        if (preg_match("/^\\(([a-z_0-9]+) = '([^']+)'\\) = \\(([a-z_0-9]+) is null\\)$/", $check, $m) === 1) {
            [, $x, $v, $c] = $m;
            $allowed = [];
            foreach ($checks as $enum) {
                if (preg_match("/^{$x} in \\((.*)\\)$/", $enum, $e) === 1) {
                    $allowed = array_map(fn (string $s): string => trim($s, " '"), explode(',', $e[1]));
                }
            }
            $row[$x] = ($row[$c] ?? null) === null ? $v : (array_values(array_diff($allowed, [$v]))[0] ?? 'OTHER');
        }
    }

    return $row;
}

/**
 * Columns a CHECK constrains: their values are not varied (identifiers are: a fresh one meets
 * the same `is null` rules).
 *
 * @return array<string, true>
 */
function checkedColumns(string $table): array
{
    $types = Schema::columns($table);
    $columns = [];
    foreach (Schema::flyway()[$table]['checks'] as $check) {
        preg_match_all('/\b([a-z_][a-z_0-9]*)\b/', $check['expression'], $m);
        foreach ($m[1] as $column) {
            if (isset($types[$column]) && $types[$column]->data_type !== 'char') {
                $columns[$column] = true;
            }
        }
    }

    return $columns;
}

function anyValue(string $type): mixed
{
    return match ($type) {
        'char' => (string) Str::uuid7(),
        'datetime', 'timestamp' => '2026-03-01 09:00:00',
        'date' => '2026-03-01',
        'time' => '09:00:00',
        'tinyint', 'int', 'bigint', 'smallint', 'decimal' => 1,
        'json' => '{}',
        default => 'any-'.Str::lower(Str::random(8)),
    };
}

it('emulates the PostgreSQL partial and expression unique index', function (string $table, array $case): void {
    $inside = [$case['key'], $case['inside']];

    expect(insertSample($table, ...$inside))->toBeNull()
        ->and(insertSample($table, ...$inside))->toBe($case['index']);

    if ($case['outside'] !== null) {
        $outside = [$case['key'], $case['outside']];
        expect(insertSample($table, ...$outside))->toBeNull()
            ->and(insertSample($table, ...$outside))->toBeNull('rows outside the predicate never collide');
    }

    if ($case['coalesced'] !== []) {
        $nulls = array_fill_keys($case['coalesced'], null);
        expect(insertSample($table, $case['key'], $nulls, $case['inside']))->toBeNull()
            ->and(insertSample($table, $case['key'], $nulls, $case['inside']))->toBe($case['index'], 'NULL keys are equal under coalesce()');
    }
})->with(emulatedIndexes());

it('compares e-mail addresses without case, as lower(email) did', function (): void {
    $case = collect(Schema::flyway()['identity_user_account']['emulated'])->firstWhere('index', 'user_email_uq');

    expect(insertSample('identity_user_account', $case['key'], $case['inside'], ['email' => 'Head@School.example']))->toBeNull()
        ->and(insertSample('identity_user_account', $case['key'], $case['inside'], ['email' => 'head@school.EXAMPLE']))->toBe('user_email_uq');
});
