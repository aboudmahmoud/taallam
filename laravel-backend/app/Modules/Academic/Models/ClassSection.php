<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Academic\ClassSectionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A class (section) of a grade in an academic year (Kotlin `ClassSection`).
 *
 * @property string $id
 * @property string $grade_node_id
 * @property string $academic_year_id
 * @property string $code
 * @property array<string, string> $name
 * @property int|null $capacity
 * @property string|null $homeroom_teacher_id
 * @property string|null $room_id
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_class_section')]
#[UseFactory(ClassSectionFactory::class)]
final class ClassSection extends Model
{
    /** @use HasFactory<ClassSectionFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'capacity' => 'integer',
            'version' => 'integer',
        ];
    }
}
