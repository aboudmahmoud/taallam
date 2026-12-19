<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Curriculum\SyllabusUnitFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A unit of a syllabus (Kotlin `SyllabusUnit`).
 *
 * @property string $id
 * @property string $syllabus_id
 * @property string $code
 * @property array<string, string> $title
 * @property int $ordinal
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_syllabus_unit')]
#[UseFactory(SyllabusUnitFactory::class)]
final class SyllabusUnit extends Model
{
    /** @use HasFactory<SyllabusUnitFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'title' => 'array',
            'ordinal' => 'integer',
            'version' => 'integer',
        ];
    }
}
