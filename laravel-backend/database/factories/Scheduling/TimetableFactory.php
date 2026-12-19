<?php

declare(strict_types=1);

namespace Database\Factories\Scheduling;

use App\Modules\Scheduling\Models\PeriodTemplate;
use App\Modules\Scheduling\Models\Timetable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Timetable> */
final class TimetableFactory extends Factory
{
    protected $model = Timetable::class;

    public function definition(): array
    {
        return ['branch_id' => (string) Str::uuid7(), 'academic_year_id' => (string) Str::uuid7(), 'period_template_id' => PeriodTemplate::factory(), 'status' => 'DRAFT', 'effective_from' => '2026-09-01'];
    }
}
