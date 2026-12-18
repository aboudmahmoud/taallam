<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshDatabase;
use Tests\Support\Schema;

/*
| Text column types (P02-T02): every PostgreSQL `text` column has the VARCHAR length, TEXT
| kind and collation of database/tools/column_types.py (codes, keys and hashes byte-exact in
| utf8mb4_bin, e-mail case-insensitive), so no provisional size is left.
*/

uses(RefreshDatabase::class);

it('gives every text column its decided type, length and collation', function (): void {
    $wrong = [];
    foreach (Schema::flyway() as $table => $definition) {
        if ($definition['handMade']) {
            continue; // P01 tables, sized by hand
        }
        $columns = Schema::columns($table);
        foreach ($definition['columns'] as $name => $column) {
            if (! isset($column['mysql'])) {
                continue;
            }
            $actual = $columns[$name];
            $expected = $column['mysql'];
            $length = DB::selectOne(
                'select character_maximum_length as len from information_schema.columns where table_schema = database() and table_name = ? and column_name = ?',
                [$table, $name],
            )->len ?? null;
            $collation = $expected['collation'] ?? 'utf8mb4_0900_ai_ci';
            if ($actual->data_type !== $expected['type']
                || ($expected['length'] !== null && (int) $length !== $expected['length'])
                || $actual->collation !== $collation) {
                $wrong[] = "{$table}.{$name}: {$actual->data_type}({$length}) {$actual->collation}";
            }
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps no provisional VARCHAR(191) except where it was decided', function (): void {
    $provisional = DB::select(
        "select concat(table_name, '.', column_name) as name from information_schema.columns
          where table_schema = database() and data_type = 'varchar' and character_maximum_length = 191"
    );
    $decided = ['email', 'permission', 'dedup_key', 'direct_key', 'destination', 'merchant_ref', 'gateway_txn_id',
        'provider_ref', 'provider_msg_id', 'reference', 'scope', 'action'];

    $unexpected = array_filter(
        array_map(fn (object $r): string => (string) ($r->name ?? ''), $provisional),
        fn (string $n): bool => ! in_array(explode('.', $n)[1], $decided, true),
    );
    expect(array_values($unexpected))->toBe([]);
});
