<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Curriculum\SyllabusLessonFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A lesson of a syllabus unit (Kotlin `SyllabusLesson`).
 *
 * @property string $id
 * @property string $syllabus_id
 * @property string $unit_id
 * @property string $code
 * @property array<string, string> $title
 * @property int $ordinal
 * @property int $planned_periods
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_syllabus_lesson')]
#[UseFactory(SyllabusLessonFactory::class)]
final class SyllabusLesson extends Model
{
    /** @use HasFactory<SyllabusLessonFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'ordinal' => 'integer',
            'planned_periods' => 'integer',
            'version' => 'integer',
        ];
    }
}
