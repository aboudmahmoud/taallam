<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Receipt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Receipt> */
final class ReceiptFactory extends Factory
{
    protected $model = Receipt::class;

    public function definition(): array
    {
        return ['number' => Str::random(24), 'payment_id' => Payment::factory(), 'branch_id' => (string) Str::uuid7(), 'year' => 2026, 'offline' => false];
    }
}
