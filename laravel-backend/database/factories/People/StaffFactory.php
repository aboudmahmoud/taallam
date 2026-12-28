<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Staff> */
final class StaffFactory extends Factory
{
    protected $model = Staff::class;

    public function definition(): array
    {
        return ['staff_code' => 'T'.Str::upper(Str::random(10)), 'branch_id' => (string) Str::uuid7(), 'full_name' => ['ar' => 'موظف'], 'job_title' => 'معلم'];
    }
}
