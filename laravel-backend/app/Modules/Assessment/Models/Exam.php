<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Assessment\ExamFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An exam: header, author, workflow status and the seed its variants derive from (Kotlin `Exam`, R12).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $subject_id
 * @property string $grade_node_id
 * @property string|null $academic_year_id
 * @property array{ar: string, en?: string|null} $title
 * @property array<string, mixed>|null $instructions
 * @property int $duration_min
 * @property string $total_marks decimal(7,2)
 * @property string $mode PAPER, ONLINE or BOTH
 * @property string $lang
 * @property string $status DRAFT, SUBMITTED, APPROVED or ARCHIVED
 * @property bool $is_template
 * @property string|null $author_id
 * @property CarbonImmutable|null $held_on
 * @property array{ar: string, en?: string|null}|null $term_label
 * @property bool $shuffle_questions
 * @property bool $shuffle_options
 * @property int $variant_count
 * @property int $seed
 * @property array<string, mixed>|null $blueprint
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $review_note
 * @property string|null $copied_from
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'assessment_exam')]
#[UseFactory(ExamFactory::class)]
final class Exam extends Model
{
    /** @use HasFactory<ExamFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'instructions' => 'array',
            'duration_min' => 'integer',
            'total_marks' => 'decimal:2',
            'is_template' => 'boolean',
            'held_on' => 'immutable_date',
            'term_label' => 'array',
            'shuffle_questions' => 'boolean',
            'shuffle_options' => 'boolean',
            'variant_count' => 'integer',
            'seed' => 'integer',
            'blueprint' => 'array',
            'submitted_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
