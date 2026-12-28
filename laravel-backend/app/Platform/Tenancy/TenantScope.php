<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Global scope of every tenant-owned model (03 §5.1 L2), the application-side replacement of the
 * PostgreSQL policy `tenant_id = platform.current_tenant()`:
 *
 *  - with a tenant in context: `where {table}.tenant_id = ?`;
 *  - on a platform path ({@see SystemAccess::asPlatform()}): no filter (explicit, audited);
 *  - otherwise: throws {@see TenantContextMissing} (fail-closed).
 *
 * Bulk inserts bypass model events; {@see TenantBuilder} stamps and checks their rows with
 * {@see self::stamp()}.
 *
 * @template TModel of Model
 *
 * @implements Scope<TModel>
 */
final class TenantScope implements Scope
{
    public const string COLUMN = 'tenant_id';

    /**
     * @param  Builder<covariant TModel>  $builder
     * @param  TModel  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $context = resolve(TenantContext::class);

        if ($context->hasTenant()) {
            $builder->where($model->qualifyColumn(self::COLUMN), $context->tenantId());

            return;
        }

        if ($context->isPlatform()) {
            return;
        }

        throw new TenantContextMissing(sprintf('No tenant in context for %s', $model::class));
    }

    /**
     * Sets or checks tenant_id on rows of a bulk insert.
     *
     * @param  array<mixed>  $values  one row or a list of rows
     * @return array<mixed>
     */
    public static function stamp(array $values): array
    {
        if ($values === []) {
            return $values;
        }

        $single = ! array_is_list($values) || ! is_array(reset($values));
        $rows = $single ? [$values] : $values;
        $context = resolve(TenantContext::class);
        $tenant = $context->tenantIdOrNull();

        foreach ($rows as $i => $row) {
            /** @var array<string, mixed> $row */
            $given = $row[self::COLUMN] ?? null;

            if ($tenant !== null) {
                if ($given !== null && $given !== $tenant) {
                    throw new CrossTenantWrite('Bulk insert of a row of another tenant');
                }
                $rows[$i][self::COLUMN] = $tenant;
            } elseif (! $context->isPlatform() || $given === null) {
                throw new TenantContextMissing('No tenant in context for a bulk insert');
            }
        }

        return $single ? $rows[0] : $rows;
    }
}
