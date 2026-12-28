<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\QuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A bank question (Kotlin `Question`, R11): metadata in place; its content lives in numbered {@see QuestionVersion}s.
 *
 * @property string $id
 * @property string $subject_id
 * @property string|null $grade_node_id
 * @property string|null $unit_id
 * @property string|null $lesson_id
 * @property string|null $objective_id
 * @property string $type
 * @property int $difficulty
 * @property string|null $bloom_level
 * @property string $default_marks decimal(6,2)
 * @property string $lang
 * @property list<string> $tags
 * @property string $status DRAFT, APPROVED or RETIRED
 * @property string|null $author_id
 * @property string $source MANUAL, IMPORT or AI
 * @property int $current_version
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string $search_text
 * @property string|null $search_words
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_question')]
#[UseFactory(QuestionFactory::class)]
final class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'difficulty' => 'integer',
            'default_marks' => 'decimal:2',
            'tags' => 'array',
            'current_version' => 'integer',
            'approved_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
