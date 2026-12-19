<?php

declare(strict_types=1);

namespace App\Modules\Content\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Content\HomeworkFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Homework set on a teaching assignment (Kotlin `Homework`, R7.1).
 *
 * @property string $id
 * @property string $teaching_assignment_id
 * @property string $teacher_id
 * @property string $subject_id
 * @property string|null $class_section_id
 * @property string|null $elective_group_id
 * @property string $branch_id
 * @property array{ar: string, en?: string|null} $title
 * @property array<string, mixed>|null $body
 * @property list<string> $file_ids
 * @property CarbonImmutable $due_at
 * @property string $max_marks decimal(7,2)
 * @property string $late_policy ACCEPT, ACCEPT_WITH_PENALTY or REJECT
 * @property string $late_penalty_pct_per_day decimal(5,2)
 * @property bool $allow_resubmit
 * @property list<string>|null $target_student_ids
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'content_homework')]
#[UseFactory(HomeworkFactory::class)]
final class Homework extends Model
{
    /** @use HasFactory<HomeworkFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'body' => 'array',
            'file_ids' => 'array',
            'due_at' => 'immutable_datetime',
            'max_marks' => 'decimal:2',
            'late_penalty_pct_per_day' => 'decimal:2',
            'allow_resubmit' => 'boolean',
            'target_student_ids' => 'array',
            'version' => 'integer',
        ];
    }
}
