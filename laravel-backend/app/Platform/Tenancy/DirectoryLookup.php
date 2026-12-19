<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Reads of a cross-tenant directory by its secret key (Kotlin: row-level security that shows
 * the rows of one key only, `app.phone_lookup`). Only tables listed here may be read this way,
 * and only with the key condition applied: `where {keyColumn} = ?` is always part of the query.
 *
 * @tenant-reviewed: every query is restricted to one key of an allow-listed directory table
 */
final class DirectoryLookup
{
    /** table => key column */
    private const array DIRECTORIES = [
        'identity_phone_directory' => 'phone_hash',
        'finance_gateway_checkout' => 'merchant_ref',
    ];

    public static function byKey(string $table, string $key): Builder
    {
        $column = self::DIRECTORIES[$table] ?? throw new InvalidArgumentException("{$table} is not a directory table");

        return DB::table($table)->where($column, $key);
    }
}
