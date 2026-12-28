<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Scheduling\PeriodSlotFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A period of the week: ISO day (1 = Monday) and number; breaks carry no lessons (Kotlin `PeriodSlot`).
 *
 * @property string $id
 * @property string $template_id
 * @property int $day_of_week
 * @property int $period_no
 * @property string $starts_at
 * @property string $ends_at
 * @property bool $is_break
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'scheduling_period_slot')]
#[UseFactory(PeriodSlotFactory::class)]
final class PeriodSlot extends Model
{
    /** @use HasFactory<PeriodSlotFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'period_no' => 'integer',
            'is_break' => 'boolean',
            'version' => 'integer',
        ];
    }
}
