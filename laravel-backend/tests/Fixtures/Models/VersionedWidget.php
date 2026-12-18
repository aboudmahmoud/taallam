<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use App\Platform\Tenancy\BelongsToTenant;
use App\Platform\Versioning\Versioned;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Tests\Fixtures\Factories\VersionedWidgetFactory;

/**
 * test_widget with optimistic versioning.
 *
 * @property string $id
 * @property string $name
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'test_widget')]
#[UseFactory(VersionedWidgetFactory::class)]
final class VersionedWidget extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<VersionedWidgetFactory> */
    use HasFactory;

    use HasUuids;
    use Versioned;

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }
}
