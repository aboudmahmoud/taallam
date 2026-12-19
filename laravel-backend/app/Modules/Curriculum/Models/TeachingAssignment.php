<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Curriculum\TeachingAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A teacher teaching a subject to a class or an elective group for a period (Kotlin `TeachingAssignment`, M4).
 *
 * @property string $id
 * @property string $academic_year_id
 * @property string $teacher_id
 * @property string $subject_id
 * @property string|null $class_section_id
 * @property string|null $elective_group_id
 * @property string $role PRIMARY or ASSISTANT
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_teaching_assignment')]
#[UseFactory(TeachingAssignmentFactory::class)]
final class TeachingAssignment extends Model
{
    /** @use HasFactory<TeachingAssignmentFactory> */
    use HasFactory;

    use TenantEntity;

    public function activeOn(CarbonImmutable $day): bool
    {
        return ! $day->lt($this->valid_from) && (! $this->valid_to instanceof CarbonImmutable || ! $day->gt($this->valid_to));
    }

    public function overlaps(CarbonImmutable $from, ?CarbonImmutable $to): bool
    {
        return ($to === null || ! $this->valid_from->gt($to)) && (! $this->valid_to instanceof CarbonImmutable || ! $this->valid_to->lt($from));
    }

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
