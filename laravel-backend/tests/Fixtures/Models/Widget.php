<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenant-owned fixture model.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'test_widget')]
final class Widget extends Model
{
    use BelongsToTenant;
    use HasUuids;
}
