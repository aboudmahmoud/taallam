<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Reads the migrated MySQL schema (information_schema) and the Flyway snapshot
 * (tests/Fixtures/schema/flyway-schema.json, written by database/tools/flyway_to_laravel.py)
 * for the schema tests of P02.
 */
final class Schema
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $flyway = null;

    /**
     * @return array<string, array{source: string, columns: array<string, array{type: string, nullable: bool}>, primaryKey: list<string>|null, foreignKeys: list<array{columns: list<string>, references: string, onDelete: string|null}>, indexes: list<array{name: string, unique: bool, columns: list<string>, where: string|null}>}>
     */
    public static function flyway(): array
    {
        return self::$flyway ??= json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/schema/flyway-schema.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, object{name: string, data_type: string, nullable: string, extra: string, precision: int|null, collation: string|null}> */
    public static function columns(string $table): array
    {
        $rows = DB::select(
            'select column_name as name, data_type as data_type, is_nullable as nullable, extra as extra, datetime_precision as `precision`, collation_name as collation
               from information_schema.columns where table_schema = database() and table_name = ? order by ordinal_position',
            [$table],
        );
        $columns = [];
        foreach ($rows as $row) {
            /** @var object{name: string, data_type: string, nullable: string, extra: string, precision: int|null, collation: string|null} $row */
            $columns[$row->name] = $row;
        }

        return $columns;
    }

    /** @return list<string> */
    public static function primaryKey(string $table): array
    {
        return array_map(
            static fn (object $r): string => (string) ($r->name ?? ''),
            DB::select(
                "select column_name as name from information_schema.key_column_usage
                  where table_schema = database() and table_name = ? and constraint_name = 'PRIMARY' order by ordinal_position",
                [$table],
            ),
        );
    }

    /** @return array<string, array{columns: list<string>, references: string, referencedColumns: list<string>, onDelete: string}> */
    public static function foreignKeys(string $table): array
    {
        $rows = DB::select(
            'select k.constraint_name as name, k.column_name as col, k.referenced_table_name as ref, k.referenced_column_name as refcol, r.delete_rule as on_delete
               from information_schema.key_column_usage k
               join information_schema.referential_constraints r on r.constraint_schema = k.constraint_schema and r.constraint_name = k.constraint_name
              where k.table_schema = database() and k.table_name = ? and k.referenced_table_name is not null
              order by k.constraint_name, k.ordinal_position',
            [$table],
        );
        $fks = [];
        foreach ($rows as $row) {
            /** @var object{name: string, col: string, ref: string, refcol: string, on_delete: string} $row */
            $fks[$row->name] ??= ['columns' => [], 'references' => $row->ref, 'referencedColumns' => [], 'onDelete' => $row->on_delete];
            $fks[$row->name]['columns'][] = $row->col;
            $fks[$row->name]['referencedColumns'][] = $row->refcol;
        }

        return $fks;
    }

    /** @return array<string, array{unique: bool, columns: list<string|null>}> index name => definition (functional parts are null) */
    public static function indexes(string $table): array
    {
        $rows = DB::select(
            'select index_name as name, non_unique as non_unique, column_name as col from information_schema.statistics
              where table_schema = database() and table_name = ? order by index_name, seq_in_index',
            [$table],
        );
        $indexes = [];
        foreach ($rows as $row) {
            /** @var object{name: string, non_unique: int, col: string|null} $row */
            $indexes[$row->name] ??= ['unique' => (int) $row->non_unique === 0, 'columns' => []];
            $indexes[$row->name]['columns'][] = $row->col;
        }

        return $indexes;
    }
}
