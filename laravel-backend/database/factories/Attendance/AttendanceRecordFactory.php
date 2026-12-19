<?php

declare(strict_types=1);

namespace Database\Factories\Attendance;

use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Models\AttendanceSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<AttendanceRecord> */
final class AttendanceRecordFactory extends Factory
{
    protected $model = AttendanceRecord::class;

    public function definition(): array
    {
        return ['student_id' => (string) Str::uuid7(), 'session_id' => AttendanceSession::factory(), 'status' => 'PRESENT', 'source' => 'MANUAL', 'taken_at' => '2026-09-08 08:00:00'];
    }
}
