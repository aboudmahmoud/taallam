<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\FeeStructure;
use App\Modules\Finance\Models\InstallmentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<InstallmentPlan> */
final class InstallmentPlanFactory extends Factory
{
    protected $model = InstallmentPlan::class;

    public function definition(): array
    {
        return ['name' => ['ar' => Str::random(20)], 'structure_id' => FeeStructure::factory(), 'is_default' => false];
    }
}
