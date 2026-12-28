<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\PayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollRun> */
final class PayrollRunFactory extends Factory
{
    protected $model = PayrollRun::class;

    public function definition(): array
    {
        return ['period' => sprintf('%04d-%02d', fake()->numberBetween(2000, 2999), fake()->numberBetween(1, 12)), 'currency' => 'EGP', 'status' => 'DRAFT', 'total_minor' => 0];
    }
}
