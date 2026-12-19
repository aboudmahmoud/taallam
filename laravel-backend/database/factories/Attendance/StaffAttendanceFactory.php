<?php

declare(strict_types=1);

namespace Database\Factories\Attendance;

use App\Modules\Attendance\Models\StaffAttendance;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StaffAttendance> */
final class StaffAttendanceFactory extends Factory
{
    protected $model = StaffAttendance::class;

    public function definition(): array
    {
        return ['staff_id' => (string) Str::uuid7(), 'branch_id' => (string) Str::uuid7(), 'on_date' => '2026-09-08', 'source' => 'MANUAL', 'status' => 'PRESENT'];
    }
}
