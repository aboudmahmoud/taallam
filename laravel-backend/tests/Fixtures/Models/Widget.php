<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Factories\WidgetFactory;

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
#[UseFactory(WidgetFactory::class)]
final class Widget extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WidgetFactory> */
    use HasFactory;

    use HasUuids;
}
