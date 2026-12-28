<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\Syllabus;
use App\Modules\Curriculum\Models\TeachingPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<TeachingPlan> */
final class TeachingPlanFactory extends Factory
{
    protected $model = TeachingPlan::class;

    public function definition(): array
    {
        return ['class_section_id' => (string) Str::uuid7(), 'syllabus_id' => Syllabus::factory(), 'subject_id' => (string) Str::uuid7(), 'term_id' => (string) Str::uuid7(), 'status' => 'DRAFT'];
    }
}
