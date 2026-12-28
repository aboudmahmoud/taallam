<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Content\PublicationFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A content item published to a class from a time (Kotlin `Publication`).
 *
 * @property string $id
 * @property string $item_id
 * @property string $class_section_id
 * @property CarbonImmutable $visible_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'content_publication')]
#[UseFactory(PublicationFactory::class)]
final class Publication extends Model
{
    /** @use HasFactory<PublicationFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'visible_from' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
