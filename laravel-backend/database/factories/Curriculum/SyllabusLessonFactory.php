<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\Syllabus;
use App\Modules\Curriculum\Models\SyllabusLesson;
use App\Modules\Curriculum\Models\SyllabusUnit;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SyllabusLesson> */
final class SyllabusLessonFactory extends Factory
{
    protected $model = SyllabusLesson::class;

    public function definition(): array
    {
        return ['code' => 'L'.Str::upper(Str::random(10)), 'syllabus_id' => Syllabus::factory(), 'unit_id' => SyllabusUnit::factory(), 'title' => ['ar' => 'درس'], 'ordinal' => 1, 'planned_periods' => 1];
    }
}
