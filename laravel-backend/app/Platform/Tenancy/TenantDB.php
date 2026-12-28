<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Query builder access to tenant-owned tables for code that cannot use a model (reports, bulk
 * statements; 03 §5.1 L3). Modules may not use the DB facade (arch test); they use this instead.
 *
 *  - table(): `where {table}.tenant_id = <context tenant>` is always applied (no tenant → throws), except on an
 *    explicit platform path ({@see SystemAccess::asPlatform()}), where it reads across tenants as the models do;
 *  - insert() here, or any insert, insertOrIgnore, insertGetId or upsert on a table() builder
 *    ({@see TenantQueryBuilder}): rows get the tenant stamped, rows of another tenant are refused (on a platform path
 *    each row names its tenant; TenantScope::stamp checks it);
 *  - transaction(): the module-side way to open a transaction (actions own their transactions).
 *
 * Raw SQL on tenant tables elsewhere is refused by the RawTenantQueries arch test unless the file
 * carries the `@tenant-reviewed` marker and is covered by isolation tests.
 */
final class TenantDB
{
    public static function table(string $table, ?string $as = null): Builder
    {
        $context = resolve(TenantContext::class);
        $connection = DB::connection();
        $query = (new TenantQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()))
            ->from($as === null ? $table : $table.' as '.$as);
        // On an explicit platform path (SystemAccess::asPlatform, audited) there is no filter, as in TenantScope.
        if (! $context->hasTenant() && $context->isPlatform()) {
            return $query;
        }

        return $query->where(($as ?? $table).'.'.TenantScope::COLUMN, $context->tenantId());
    }

    /**
     * @param  array<mixed>  $values  one row or a list of rows
     */
    public static function insert(string $table, array $values): bool
    {
        return DB::table($table)->insert(TenantScope::stamp($values));
    }

    /**
     * `insert … on conflict do nothing`: rows get the tenant stamped. Returns how many were new.
     *
     * @param  array<mixed>  $values  one row or a list of rows
     */
    public static function insertOrIgnore(string $table, array $values): int
    {
        return DB::table($table)->insertOrIgnore(TenantScope::stamp($values));
    }

    /**
     * `insert … on duplicate key update`: rows get the tenant stamped; `$update` columns (or expressions) are set on a
     * duplicate. Returns the affected-row count MySQL reports.
     *
     * @param  array<mixed>  $values  one row or a list of rows
     * @param  non-empty-list<non-empty-string>  $uniqueBy
     * @param  array<array-key, mixed>  $update
     */
    public static function upsert(string $table, array $values, array $uniqueBy, array $update): int
    {
        return DB::table($table)->upsert(TenantScope::stamp($values), $uniqueBy, $update);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @param  int<1, max>  $attempts
     * @return T
     */
    public static function transaction(Closure $callback, int $attempts = 1): mixed
    {
        if (self::$flat > 0 && DB::transactionLevel() > 0) {
            return $callback();
        }

        return DB::transaction($callback, $attempts);
    }

    /**
     * One transaction in which nested {@see transaction()} calls join the outer one instead of opening a savepoint
     * each. For bulk work whose unit is all or nothing anyway (an import row): any exception rolls the whole unit back,
     * so the savepoints, two round trips each and about nine per imported student, bought nothing.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function flatTransaction(Closure $callback): mixed
    {
        return DB::transaction(static function () use ($callback): mixed {
            self::$flat++;
            try {
                return $callback();
            } finally {
                self::$flat--;
            }
        });
    }

    private static int $flat = 0;
}
