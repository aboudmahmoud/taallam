<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Curriculum\SyllabusFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A syllabus of a subject for a grade and year (Kotlin `Syllabus`, R5.1).
 *
 * @property string $id
 * @property string $subject_id
 * @property string $grade_node_id
 * @property string $academic_year_id
 * @property string $status DRAFT or APPROVED
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_syllabus')]
#[UseFactory(SyllabusFactory::class)]
final class Syllabus extends Model
{
    /** @use HasFactory<SyllabusFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'version' => 'integer',
        ];
    }
}
