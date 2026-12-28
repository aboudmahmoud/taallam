<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Guardian;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Guardian> */
final class GuardianFactory extends Factory
{
    protected $model = Guardian::class;

    public function definition(): array
    {
        return ['phone_e164' => '+2010'.random_int(10000000, 99999999), 'full_name' => ['ar' => 'ولي أمر']];
    }
}
