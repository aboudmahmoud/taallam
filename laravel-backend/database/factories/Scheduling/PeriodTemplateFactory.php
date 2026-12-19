<?php

declare(strict_types=1);

namespace Database\Factories\Scheduling;

use App\Modules\Scheduling\Models\PeriodTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PeriodTemplate> */
final class PeriodTemplateFactory extends Factory
{
    protected $model = PeriodTemplate::class;

    public function definition(): array
    {
        return ['name' => ['ar' => 'اليوم '.Str::random(12)], 'branch_id' => (string) Str::uuid7()];
    }
}
