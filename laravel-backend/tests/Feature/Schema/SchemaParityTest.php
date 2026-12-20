<?php

declare(strict_types=1);

use App\Platform\Database\Dialect;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;
use Tests\Support\Schema;

/*
| The migrated MySQL schema against the final Flyway schema (P02, 04 Appendix A): every
| table, column, nullability, type family, primary key and foreign key. Generated helper
| columns (partial-unique emulation, search text) are the only extra columns allowed.
*/

uses(RefreshDatabase::class);

const PG_TO_MYSQL = [
    'uuid' => ['char'], 'text' => ['varchar', 'text', 'mediumtext', 'char'], 'jsonb' => ['json'], 'uuid[]' => ['json'],
    'text[]' => ['json'], 'timestamptz' => ['datetime'], 'date' => ['date'], 'time' => ['time'], 'bigint' => ['bigint'],
    'int' => ['int'], 'integer' => ['int'], 'smallint' => ['smallint'], 'boolean' => ['tinyint'], 'doubleprecision' => ['double'],
    'real' => ['float', 'double'], 'char(3)' => ['char'],
];

/** @return array<string, array{string}> */
function flywayTables(): array
{
    $tables = [];
    foreach (array_keys(Schema::flyway()) as $table) {
        $tables[$table] = [$table];
    }

    return $tables;
}

it('migrates every Flyway table with its columns, keys and types', function (string $table): void {
    $expected = Schema::flyway()[$table];
    $actual = Schema::columns($table);
    expect($actual)->not->toBeEmpty("{$table} does not exist");

    foreach ($expected['columns'] as $name => $column) {
        expect(array_key_exists($name, $actual))->toBeTrue("{$table}.{$name} is missing");
        $mysql = $actual[$name];
        $families = PG_TO_MYSQL[$column['type']] ?? (str_starts_with($column['type'], 'numeric') ? ['decimal'] : []);
        if ($families === ['json'] && Dialect::isMariaDb()) {
            $families[] = 'longtext'; // MariaDB's JSON is LONGTEXT with a json_valid CHECK
        }
        expect($mysql->nullable === 'YES')->toBe($column['nullable'], "{$table}.{$name} nullability")
            ->and(in_array($mysql->data_type, $families, true))->toBeTrue("{$table}.{$name}: {$mysql->data_type} for {$column['type']}");
        if ($column['type'] === 'timestamptz') {
            expect((int) $mysql->precision)->toBe(6, "{$table}.{$name} keeps microseconds");
        }
    }

    foreach ($actual as $name => $mysql) {
        if ($name === 'search_words' && $expected['fulltext'] !== null) {
            continue; // the FULLTEXT column replacing the GIN / tsvector search (P02-T07)
        }
        if (! array_key_exists($name, $expected['columns'])) {
            expect($mysql->extra)->toMatch('/(VIRTUAL|STORED) GENERATED/', "{$table}.{$name} is not in Flyway and not a generated helper");
        }
    }

    expect(Schema::primaryKey($table))->toBe($expected['primaryKey'] ?? []);

    $fks = Schema::foreignKeys($table);
    foreach ($expected['foreignKeys'] as $fk) {
        $match = array_filter($fks, fn (array $m): bool => $m['references'] === $fk['references']
            && array_slice($m['columns'], -count($fk['columns'])) === $fk['columns']);
        expect($match)->not->toBeEmpty("{$table} (".implode(', ', $fk['columns']).") → {$fk['references']}");
        $onDelete = ['cascade' => 'CASCADE', 'set null' => 'SET NULL'][$fk['onDelete'] ?? ''] ?? 'NO ACTION';
        expect(array_values($match)[0]['onDelete'])->toBeIn([$onDelete, $onDelete === 'NO ACTION' ? 'RESTRICT' : $onDelete]);
    }
    expect(count($fks))->toBe(count($expected['foreignKeys']), "{$table} has foreign keys Flyway does not have");
})->with(flywayTables());

it('has exactly the Flyway tables besides the framework and test tables', function (): void {
    $tables = array_map(
        static fn (object $r): string => (string) ($r->name ?? ''),
        DB::select('select table_name as name from information_schema.tables where table_schema = database()'),
    );
    $framework = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'platform_change_seq', 'platform_realtime_event', 'testing_schema_fingerprint'];

    $unexpected = array_filter($tables, fn (string $t): bool => ! array_key_exists($t, Schema::flyway()) && ! in_array($t, $framework, true) && ! str_starts_with($t, 'test_'));
    expect(array_values($unexpected))->toBe([])
        ->and(count(Schema::flyway()))->toBe(220);
});
