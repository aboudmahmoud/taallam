<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\CashierShift;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CashierShift> */
final class CashierShiftFactory extends Factory
{
    protected $model = CashierShift::class;

    public function definition(): array
    {
        return ['opening_float_minor' => random_int(0, 1000000), 'branch_id' => (string) Str::uuid7(), 'cashier_id' => (string) Str::uuid7(), 'opened_at' => '2026-09-01 08:00:00', 'currency' => 'EGP', 'status' => 'OPEN'];
    }
}
