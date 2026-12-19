<?php

declare(strict_types=1);

namespace Database\Factories\Attendance;

use App\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<AttendanceSession> */
final class AttendanceSessionFactory extends Factory
{
    protected $model = AttendanceSession::class;

    public function definition(): array
    {
        return ['class_section_id' => (string) Str::uuid7(), 'branch_id' => (string) Str::uuid7(), 'on_date' => '2026-09-08', 'mode' => 'DAILY', 'submitted_at' => '2026-09-08 08:00:00'];
    }
}
