<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Exam;
use App\Modules\Assessment\Models\Sitting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Sitting> */
final class SittingFactory extends Factory
{
    protected $model = Sitting::class;

    public function definition(): array
    {
        return [
            'exam_id' => Exam::factory(), 'title' => ['ar' => 'جلسة'], 'class_ids' => [], 'window_start' => now()->subHour(), 'window_end' => now()->addHour(),
            'duration_min' => 60, 'seed' => 7,
        ];
    }
}
