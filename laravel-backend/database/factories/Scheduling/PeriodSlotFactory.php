<?php

declare(strict_types=1);

namespace Database\Factories\Scheduling;

use App\Modules\Scheduling\Models\PeriodSlot;
use App\Modules\Scheduling\Models\PeriodTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PeriodSlot> */
final class PeriodSlotFactory extends Factory
{
    protected $model = PeriodSlot::class;

    public function definition(): array
    {
        return ['period_no' => random_int(1, 2_000_000_000), 'template_id' => PeriodTemplate::factory(), 'day_of_week' => 1, 'starts_at' => '08:00:00', 'ends_at' => '08:45:00', 'is_break' => false];
    }
}
