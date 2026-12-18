<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Staff;
use App\Modules\People\Models\StaffTeachable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StaffTeachable> */
final class StaffTeachableFactory extends Factory
{
    protected $model = StaffTeachable::class;

    public function definition(): array
    {
        return ['subject_id' => (string) Str::uuid7(), 'staff_id' => Staff::factory()];
    }
}
