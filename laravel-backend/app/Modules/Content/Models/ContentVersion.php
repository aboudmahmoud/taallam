<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Content\ContentVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An immutable published snapshot of a content item (Kotlin `ContentVersion`).
 *
 * @property string $id
 * @property string $item_id
 * @property int $number
 * @property string $kind
 * @property array{ar: string, en?: string|null} $title
 * @property array<string, mixed>|null $body
 * @property list<string> $file_ids
 * @property string|null $video_url
 * @property CarbonImmutable $published_at
 * @property string|null $published_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'content_item_version')]
#[UseFactory(ContentVersionFactory::class)]
final class ContentVersion extends Model
{
    /** @use HasFactory<ContentVersionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'title' => 'array',
            'body' => 'array',
            'file_ids' => 'array',
            'published_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
