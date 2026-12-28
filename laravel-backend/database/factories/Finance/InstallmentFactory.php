<?php

declare(strict_types=1);

namespace Database\Factories\Finance;

use App\Modules\Finance\Models\Installment;
use App\Modules\Finance\Models\InstallmentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Installment> */
final class InstallmentFactory extends Factory
{
    protected $model = Installment::class;

    public function definition(): array
    {
        return ['ordinal' => random_int(1, 1000000), 'plan_id' => InstallmentPlan::factory(), 'due_on' => '2026-09-01', 'share_pct' => '100'];
    }
}
