<?php

declare(strict_types=1);

namespace App\Modules\Grading\Models;

use App\Platform\Database\TriggerFallbacks;
use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Grading\MarkFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's mark in an assessment: a value, or a special mark ABS / EXC / CHEAT (Kotlin `Mark`). Once published it changes only through an amendment (a database trigger guards it).
 *
 * @property string $id
 * @property string $assessment_id
 * @property string $student_id
 * @property string|null $value
 * @property string|null $special
 * @property string|null $comment
 * @property string $source
 * @property bool $published
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'grading_mark')]
#[UseFactory(MarkFactory::class)]
final class Mark extends Model
{
    /** @use HasFactory<MarkFactory> */
    use HasFactory;

    use TenantEntity;

    /** The published-mark guard where the database has no triggers ({@see TriggerFallbacks}). */
    protected static function booted(): void
    {
        self::updating(TriggerFallbacks::guardPublishedMark(...));
        self::deleting(TriggerFallbacks::guardPublishedMark(...));
    }

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'published' => 'boolean',
            'version' => 'integer',
        ];
    }
}
