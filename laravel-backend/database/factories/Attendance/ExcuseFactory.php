<?php

declare(strict_types=1);

namespace Database\Factories\Attendance;

use App\Modules\Attendance\Models\Excuse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Excuse> */
final class ExcuseFactory extends Factory
{
    protected $model = Excuse::class;

    public function definition(): array
    {
        return ['reason' => Str::random(24), 'student_id' => (string) Str::uuid7(), 'from_date' => '2026-09-08', 'to_date' => '2026-09-08'];
    }
}
