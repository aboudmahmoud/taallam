<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Scheduling\TimetableFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A branch timetable for a year (or a term) taking effect on a date (Kotlin `Timetable`).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $academic_year_id
 * @property string|null $term_id
 * @property string $period_template_id
 * @property string $status
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $published_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'scheduling_timetable')]
#[UseFactory(TimetableFactory::class)]
final class Timetable extends Model
{
    /** @use HasFactory<TimetableFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date',
            'published_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
