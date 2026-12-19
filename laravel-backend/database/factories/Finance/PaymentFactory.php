<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Payment> */
final class PaymentFactory extends Factory
{
    protected $model = Payment::class;

    public function definition(): array
    {
        return ['idempotency_key' => Str::random(32), 'student_id' => (string) Str::uuid7(), 'branch_id' => (string) Str::uuid7(), 'method' => 'CASH', 'amount_minor' => 100, 'currency' => 'EGP', 'collected_at' => '2026-09-01 08:00:00', 'status' => 'POSTED', 'invoice_ids' => []];
    }
}
