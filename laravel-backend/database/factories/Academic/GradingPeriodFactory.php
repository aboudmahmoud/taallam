<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\GradingPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<GradingPeriod> */
final class GradingPeriodFactory extends Factory
{
    protected $model = GradingPeriod::class;

    public function definition(): array
    {
        return ['name' => ['ar' => 'شهر '.Str::random(6)], 'academic_year_id' => AcademicYear::factory(), 'kind' => 'MONTH', 'starts_on' => '2026-09-01', 'ends_on' => '2026-09-30'];
    }
}
