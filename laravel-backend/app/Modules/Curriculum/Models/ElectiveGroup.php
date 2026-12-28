<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Curriculum\ElectiveGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Students of several classes taking one subject together (Kotlin `ElectiveGroup`, R4.2).
 *
 * @property string $id
 * @property string $academic_year_id
 * @property string $subject_id
 * @property array<string, string> $name
 * @property int|null $weekly_periods
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_elective_group')]
#[UseFactory(ElectiveGroupFactory::class)]
final class ElectiveGroup extends Model
{
    /** @use HasFactory<ElectiveGroupFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'weekly_periods' => 'integer',
            'version' => 'integer',
        ];
    }
}
