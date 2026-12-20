<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/**
 * For every tenant-owned model (03 §5.1 L2):
 *
 *  - reads are filtered by {@see TenantScope} (other tenant's ids → not found → 404);
 *  - creating sets tenant_id from the context and rejects another tenant's id;
 *  - updating may not change tenant_id; updating or deleting a row of another tenant is rejected;
 *  - without a tenant in context every read and write throws (fail-closed), except on an explicit
 *    platform path, where a create must name its tenant.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $context = resolve(TenantContext::class);
            $given = $model->getAttribute(TenantScope::COLUMN);

            if (! $context->hasTenant()) {
                if ($context->isPlatform() && is_string($given) && $given !== '') {
                    return;
                }

                throw new TenantContextMissing(sprintf('No tenant in context to create %s', $model::class));
            }

            $tenant = $context->tenantId();
            if ($given !== null && $given !== $tenant) {
                throw new CrossTenantWrite(sprintf('Creating %s of another tenant', $model::class));
            }

            $model->setAttribute(TenantScope::COLUMN, $tenant);
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty(TenantScope::COLUMN)) {
                throw new CrossTenantWrite(sprintf('The tenant of %s cannot change', $model::class));
            }
            self::assertSameTenant($model);
        });

        static::deleting(function (Model $model): void {
            self::assertSameTenant($model);
        });
    }

    /**
     * @param  Builder  $query
     * @return TenantBuilder<$this>
     */
    public function newEloquentBuilder($query): TenantBuilder
    {
        return (new TenantBuilder($query))->setModel($this);
    }

    private static function assertSameTenant(Model $model): void
    {
        $context = resolve(TenantContext::class);
        if ($context->isPlatform() && ! $context->hasTenant()) {
            return;
        }

        if ($model->getOriginal(TenantScope::COLUMN) !== $context->tenantId()) {
            throw new CrossTenantWrite(sprintf('Writing %s of another tenant', $model::class));
        }
    }
}
