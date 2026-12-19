<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\ExpenseCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Expense> */
final class ExpenseFactory extends Factory
{
    protected $model = Expense::class;

    public function definition(): array
    {
        return ['description' => Str::random(24), 'branch_id' => (string) Str::uuid7(), 'category_id' => ExpenseCategory::factory(), 'amount_minor' => 100, 'currency' => 'EGP', 'spent_on' => '2026-09-01', 'status' => 'PENDING'];
    }
}
