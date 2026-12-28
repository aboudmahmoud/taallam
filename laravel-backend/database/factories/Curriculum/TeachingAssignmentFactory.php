<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\TeachingAssignment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<TeachingAssignment> */
final class TeachingAssignmentFactory extends Factory
{
    protected $model = TeachingAssignment::class;

    public function definition(): array
    {
        return [
            'teacher_id' => (string) Str::uuid7(), 'academic_year_id' => (string) Str::uuid7(), 'subject_id' => (string) Str::uuid7(),
            'class_section_id' => (string) Str::uuid7(), 'role' => 'PRIMARY', 'valid_from' => '2026-09-01',
        ];
    }
}
