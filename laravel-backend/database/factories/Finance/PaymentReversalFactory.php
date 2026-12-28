<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentReversal;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PaymentReversal> */
final class PaymentReversalFactory extends Factory
{
    protected $model = PaymentReversal::class;

    public function definition(): array
    {
        return ['reason' => Str::random(24), 'payment_id' => Payment::factory(), 'kind' => 'REFUND', 'amount_minor' => 100, 'currency' => 'EGP', 'requested_by' => (string) Str::uuid7(), 'status' => 'REQUESTED'];
    }
}
