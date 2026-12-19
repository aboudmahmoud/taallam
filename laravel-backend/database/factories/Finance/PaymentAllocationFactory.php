<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PaymentAllocation> */
final class PaymentAllocationFactory extends Factory
{
    protected $model = PaymentAllocation::class;

    public function definition(): array
    {
        return ['amount_minor' => random_int(1, 1000000), 'payment_id' => Payment::factory(), 'invoice_id' => Invoice::factory()];
    }
}
