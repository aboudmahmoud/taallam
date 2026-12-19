<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Curriculum\PlanItemFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A lesson planned for a week (Kotlin `PlanItem`).
 *
 * @property string $id
 * @property string $plan_id
 * @property string $lesson_id
 * @property CarbonImmutable $week_start
 * @property int $ordinal
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'curriculum_plan_item')]
#[UseFactory(PlanItemFactory::class)]
final class PlanItem extends Model
{
    /** @use HasFactory<PlanItemFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'week_start' => 'immutable_date',
            'ordinal' => 'integer',
            'version' => 'integer',
        ];
    }
}
