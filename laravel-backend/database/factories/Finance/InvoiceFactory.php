<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\Invoice;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Invoice> */
final class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    public function definition(): array
    {
        return ['number' => Str::random(24), 'student_id' => (string) Str::uuid7(), 'branch_id' => (string) Str::uuid7(), 'issued_on' => '2026-09-01', 'due_on' => '2026-09-15', 'total_minor' => 100, 'currency' => 'EGP', 'status' => 'OPEN', 'source' => 'AD_HOC'];
    }
}
