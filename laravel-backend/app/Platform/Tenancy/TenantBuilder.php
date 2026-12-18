<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Eloquent builder of tenant-owned models: the bulk writes that skip model events (insert,
 * insertGetId, insertOrIgnore, upsert) get the tenant stamped and checked by {@see TenantScope::stamp()};
 * inserts from a sub-select are refused (use TenantDB and review them).
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
final class TenantBuilder extends Builder
{
    private const array STAMPED = ['insert', 'insertgetid', 'insertorignore', 'insertorignorereturning'];

    private const array REFUSED = ['insertusing', 'insertorignoreusing'];

    /**
     * @param  array<mixed>  $values
     * @param  array<string>|string  $uniqueBy
     * @param  array<mixed>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if ($values !== [] && is_array($update)) {
            $update = array_values(array_filter(
                $update,
                fn (mixed $column, int|string $key): bool => $column !== TenantScope::COLUMN && $key !== TenantScope::COLUMN,
                ARRAY_FILTER_USE_BOTH,
            ));
        }

        $values = TenantScope::stamp($values);

        return parent::upsert($values, $uniqueBy, $update ?? array_values(array_diff(array_keys(is_array(reset($values)) ? reset($values) : $values), [TenantScope::COLUMN])));
    }

    /**
     * @param  string  $method
     * @param  array<mixed>  $parameters
     */
    public function __call($method, $parameters)
    {
        $lower = strtolower($method);

        if (in_array($lower, self::REFUSED, true)) {
            throw new CrossTenantWrite(sprintf('%s on a tenant model is not allowed; use TenantDB', $method));
        }

        if (in_array($lower, self::STAMPED, true) && isset($parameters[0]) && is_array($parameters[0])) {
            $parameters[0] = TenantScope::stamp($parameters[0]);
        }

        return parent::__call($method, $parameters);
    }
}
