<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffContract;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StaffContract> */
final class StaffContractFactory extends Factory
{
    protected $model = StaffContract::class;

    public function definition(): array
    {
        return ['monthly_minor' => random_int(1, 900_000_000), 'currency' => 'EGP', 'staff_id' => Staff::factory(), 'kind' => 'FULL_TIME', 'starts_on' => '2026-09-01', 'pay_basis' => 'MONTHLY'];
    }
}
