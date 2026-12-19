<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\FeeAssignment;
use App\Modules\Finance\Models\FeeStructure;
use App\Modules\Finance\Models\InstallmentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<FeeAssignment> */
final class FeeAssignmentFactory extends Factory
{
    protected $model = FeeAssignment::class;

    public function definition(): array
    {
        return ['student_id' => (string) Str::uuid7(), 'structure_id' => FeeStructure::factory(), 'plan_id' => InstallmentPlan::factory(), 'optional_items' => [], 'status' => 'ACTIVE'];
    }
}
