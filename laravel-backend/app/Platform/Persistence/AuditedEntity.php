<?php

declare(strict_types=1);

namespace App\Platform\Persistence;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * UUIDv7 ids, microsecond timestamps and the `created_by` / `updated_by` columns filled from
 * the user of the request context (Kotlin `AuditedEntity`).
 *
 * @phpstan-require-extends Model
 */
trait AuditedEntity
{
    use HasUuids;

    public static function bootAuditedEntity(): void
    {
        static::creating(function (Model $model): void {
            $user = resolve(TenantContext::class)->userIdOrNull();
            if ($model->getAttribute('created_by') === null) {
                $model->setAttribute('created_by', $user);
            }
            $model->setAttribute('updated_by', $user);
        });

        static::updating(function (Model $model): void {
            $model->setAttribute('updated_by', resolve(TenantContext::class)->userIdOrNull());
        });
    }

    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.u';
    }
}
