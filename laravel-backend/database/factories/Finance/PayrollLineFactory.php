<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\PayrollLine;
use App\Modules\Finance\Models\PayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<PayrollLine> */
final class PayrollLineFactory extends Factory
{
    protected $model = PayrollLine::class;

    public function definition(): array
    {
        return ['staff_id' => (string) Str::uuid7(), 'run_id' => PayrollRun::factory(), 'base_minor' => 0, 'sessions' => 0, 'sessions_minor' => 0, 'deductions_minor' => 0, 'net_minor' => 0, 'absent_days' => 0];
    }
}
