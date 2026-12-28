<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\LearningObjective;
use App\Modules\Curriculum\Models\SyllabusLesson;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<LearningObjective> */
final class LearningObjectiveFactory extends Factory
{
    protected $model = LearningObjective::class;

    public function definition(): array
    {
        return ['code' => 'O'.Str::upper(Str::random(10)), 'lesson_id' => SyllabusLesson::factory(), 'text' => ['ar' => 'هدف']];
    }
}
