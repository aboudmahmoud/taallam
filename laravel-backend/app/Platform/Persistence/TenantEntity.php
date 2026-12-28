<?php

declare(strict_types=1);

namespace App\Platform\Persistence;

use App\Platform\Tenancy\BelongsToTenant;
use App\Platform\Versioning\Versioned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The columns every tenant-owned table of the Kotlin backend has (`TenantEntity`): UUIDv7 id,
 * tenant_id, version, created_at/created_by, updated_at/updated_by and deleted_at.
 *
 *  - reads and writes stay in the context's tenant ({@see BelongsToTenant});
 *  - updates are optimistic on `version` ({@see Versioned});
 *  - deletes are soft (`deleted_at`), as `softDelete()` in Kotlin;
 *  - `created_by` / `updated_by` come from the user of the request context;
 *  - timestamps keep microseconds (`DATETIME(6)`, UTC).
 *
 * @phpstan-require-extends Model
 */
trait TenantEntity
{
    use AuditedEntity;
    use BelongsToTenant;
    use SoftDeletes;
    use Versioned;

    /** A new row starts at version 0, as the column default (and JPA). */
    public function initializeTenantEntity(): void
    {
        if (! array_key_exists('version', $this->attributes)) {
            $this->attributes['version'] = 0;
        }
    }
}
