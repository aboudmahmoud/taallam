<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\CashierShift;
use App\Modules\Finance\Models\ReceiptBlock;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ReceiptBlock> */
final class ReceiptBlockFactory extends Factory
{
    protected $model = ReceiptBlock::class;

    public function definition(): array
    {
        return ['device_id' => Str::random(24), 'shift_id' => CashierShift::factory(), 'branch_id' => (string) Str::uuid7(), 'prefix' => 'O-', 'from_no' => 1, 'to_no' => 10];
    }
}
