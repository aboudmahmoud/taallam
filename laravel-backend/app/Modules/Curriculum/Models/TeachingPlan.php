<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Curriculum\TeachingPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A term plan of a class and subject (Kotlin `TeachingPlan`, R5.2).
 *
 * @property string $id
 * @property string $syllabus_id
 * @property string $class_section_id
 * @property string $subject_id
 * @property string $term_id
 * @property string $status DRAFT, SUBMITTED or APPROVED
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_teaching_plan')]
#[UseFactory(TeachingPlanFactory::class)]
final class TeachingPlan extends Model
{
    /** @use HasFactory<TeachingPlanFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }
}
