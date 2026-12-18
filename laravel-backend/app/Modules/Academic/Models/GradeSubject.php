<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Academic\GradeSubjectFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A subject offered in a grade (Kotlin `GradeSubject`). Removed rows are deleted, not soft-deleted, as in Kotlin.
 *
 * @property string $id
 * @property string $grade_node_id
 * @property string $subject_id
 * @property int|null $weekly_periods
 * @property bool $graded
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_grade_subject')]
#[UseFactory(GradeSubjectFactory::class)]
final class GradeSubject extends Model
{
    /** @use HasFactory<GradeSubjectFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'weekly_periods' => 'integer',
            'graded' => 'boolean',
            'version' => 'integer',
        ];
    }
}
