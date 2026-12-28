<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffQualification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StaffQualification> */
final class StaffQualificationFactory extends Factory
{
    protected $model = StaffQualification::class;

    public function definition(): array
    {
        return ['title' => Str::random(12), 'staff_id' => Staff::factory()];
    }
}
