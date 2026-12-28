<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\FinanceSetting;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<FinanceSetting> */
final class FinanceSettingFactory extends Factory
{
    protected $model = FinanceSetting::class;

    public function definition(): array
    {
        return ['receipt_footer' => Str::random(24), 'late_fee_minor' => 0];
    }
}
