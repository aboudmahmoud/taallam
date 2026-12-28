<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\LessonDelivery;
use App\Modules\Curriculum\Models\SyllabusLesson;
use App\Modules\Curriculum\Models\TeachingPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<LessonDelivery> */
final class LessonDeliveryFactory extends Factory
{
    protected $model = LessonDelivery::class;

    public function definition(): array
    {
        return ['teacher_id' => (string) Str::uuid7(), 'lesson_id' => SyllabusLesson::factory(), 'plan_id' => TeachingPlan::factory(), 'taught_on' => '2026-09-08'];
    }
}
