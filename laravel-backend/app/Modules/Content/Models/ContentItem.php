<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Content\ContentItemFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A teacher's library item (Kotlin `ContentItem`, R6.1): the editable draft; published versions are {@see ContentVersion}.
 *
 * @property string $id
 * @property string $owner_teacher_id
 * @property string $branch_id
 * @property string $subject_id
 * @property string|null $unit_id
 * @property string|null $lesson_id
 * @property string $kind DOC, PDF, VIDEO_LINK or FILE
 * @property array{ar: string, en?: string|null} $title
 * @property array<string, mixed>|null $body
 * @property list<string> $file_ids
 * @property string|null $video_url
 * @property int|null $published_version
 * @property bool $draft_changed
 * @property string|null $copied_from
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'content_item')]
#[UseFactory(ContentItemFactory::class)]
final class ContentItem extends Model
{
    /** @use HasFactory<ContentItemFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'body' => 'array',
            'file_ids' => 'array',
            'published_version' => 'integer',
            'draft_changed' => 'boolean',
            'version' => 'integer',
        ];
    }
}
