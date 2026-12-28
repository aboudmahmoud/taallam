<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\FeeStructure;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<FeeStructure> */
final class FeeStructureFactory extends Factory
{
    protected $model = FeeStructure::class;

    public function definition(): array
    {
        return ['name' => ['ar' => Str::random(20)], 'branch_id' => (string) Str::uuid7(), 'academic_year_id' => (string) Str::uuid7(), 'grade_node_id' => (string) Str::uuid7(), 'currency' => 'EGP', 'status' => 'ACTIVE', 'total_minor' => 0];
    }
}
