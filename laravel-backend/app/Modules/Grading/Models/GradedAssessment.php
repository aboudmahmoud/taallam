<?php

declare(strict_types=1);

namespace App\Modules\Grading\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Grading\GradedAssessmentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * An assessment of one teaching assignment (a class or elective group in one subject) in a grading period (Kotlin `GradedAssessment`, M15).
 *
 * @property string $id
 * @property string $teaching_assignment_id
 * @property string $academic_year_id
 * @property string $branch_id
 * @property string $subject_id
 * @property string|null $class_section_id
 * @property string|null $elective_group_id
 * @property string|null $grade_node_id
 * @property string $category_key
 * @property string $grading_period_id
 * @property array<string, string|null> $title
 * @property CarbonImmutable|null $held_on
 * @property string $max_marks
 * @property string|null $exam_id
 * @property string|null $sitting_id
 * @property string $source
 * @property string $batch_status
 * @property CarbonImmutable|null $release_on
 * @property string|null $submitted_by
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $published_by
 * @property CarbonImmutable|null $published_at
 * @property string|null $review_note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'grading_assessment')]
#[UseFactory(GradedAssessmentFactory::class)]
final class GradedAssessment extends Model
{
    /** @use HasFactory<GradedAssessmentFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'held_on' => 'immutable_date',
            'max_marks' => 'decimal:2',
            'release_on' => 'immutable_date',
            'submitted_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
