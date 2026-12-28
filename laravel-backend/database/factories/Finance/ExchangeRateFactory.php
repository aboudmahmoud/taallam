<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\ExchangeRate;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExchangeRate> */
final class ExchangeRateFactory extends Factory
{
    protected $model = ExchangeRate::class;

    public function definition(): array
    {
        return ['rate' => sprintf('%d.%08d', fake()->numberBetween(1, 99_999), fake()->numberBetween(0, 99_999_999)), 'base' => 'USD', 'quote' => 'EGP', 'valid_from' => fake()->unique()->date()];
    }
}
