<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use Illuminate\Database\Query\Builder;

/**
 * The builder {@see TenantDB::table()} returns. Its tenant filter only narrows reads, updates and deletes, so writes that
 * add rows go through {@see TenantScope::stamp()} as they do on a tenant model: the context's tenant is stamped, a row of
 * another tenant is refused, and on the platform path every row must name its tenant. Inserts from a sub-select would
 * escape that check and are refused.
 */
final class TenantQueryBuilder extends Builder
{
    /** @param  array<mixed>  $values */
    public function insert(array $values)
    {
        return parent::insert(TenantScope::stamp($values));
    }

    /** @param  array<mixed>  $values */
    public function insertOrIgnore(array $values)
    {
        return parent::insertOrIgnore(TenantScope::stamp($values));
    }

    /** @param  array<mixed>  $values */
    public function insertGetId(array $values, $sequence = null)
    {
        return parent::insertGetId(TenantScope::stamp($values), $sequence);
    }

    /**
     * @param  array<mixed>  $values
     * @param  non-empty-string|non-empty-array<int, non-empty-string>  $uniqueBy
     * @param  array<mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if (is_array($update)) {
            // A conflicting row keeps its tenant.
            $update = array_filter($update, static fn (mixed $column, int|string $key): bool => $column !== TenantScope::COLUMN && $key !== TenantScope::COLUMN, ARRAY_FILTER_USE_BOTH);
        }

        return parent::upsert(TenantScope::stamp($values), $uniqueBy, $update);
    }

    /** @param  array<string>  $columns */
    public function insertUsing(array $columns, $query): never
    {
        throw new CrossTenantWrite('insertUsing on a tenant table is not allowed; insert the rows');
    }

    /** @param  array<string>  $columns */
    public function insertOrIgnoreUsing(array $columns, $query): never
    {
        throw new CrossTenantWrite('insertOrIgnoreUsing on a tenant table is not allowed; insert the rows');
    }
}
