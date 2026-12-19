<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\Syllabus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Syllabus> */
final class SyllabusFactory extends Factory
{
    protected $model = Syllabus::class;

    public function definition(): array
    {
        return ['subject_id' => (string) Str::uuid7(), 'grade_node_id' => (string) Str::uuid7(), 'academic_year_id' => (string) Str::uuid7(), 'status' => 'DRAFT'];
    }
}
