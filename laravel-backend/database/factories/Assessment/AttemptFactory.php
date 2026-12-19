<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Attempt;
use App\Modules\Assessment\Models\Sitting;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Attempt> */
final class AttemptFactory extends Factory
{
    protected $model = Attempt::class;

    public function definition(): array
    {
        return [
            'sitting_id' => Sitting::factory(), 'student_id' => (string) Str::uuid7(), 'number' => 1, 'variant_label' => 'A', 'status' => 'IN_PROGRESS',
            'started_at' => now(), 'deadline_at' => now()->addHour(), 'last_seen_at' => now(), 'max_score' => '10.00',
        ];
    }
}
