<?php

declare(strict_types=1);

namespace App\Modules\Academic\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Academic\GradingPeriodFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A grading period (MONTH, TERM, YEAR, CUSTOM) of a year (Kotlin `GradingPeriod`).
 *
 * @property string $id
 * @property string $academic_year_id
 * @property string|null $term_id
 * @property string $kind
 * @property array<string, string> $name
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'academic_grading_period')]
#[UseFactory(GradingPeriodFactory::class)]
final class GradingPeriod extends Model
{
    /** @use HasFactory<GradingPeriodFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
