<?php

declare(strict_types=1);

namespace Database\Factories\Grading;

use App\Modules\Grading\Models\GradedAssessment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<GradedAssessment> */
final class GradedAssessmentFactory extends Factory
{
    protected $model = GradedAssessment::class;

    public function definition(): array
    {
        return [
            'teaching_assignment_id' => (string) Str::uuid7(), 'academic_year_id' => (string) Str::uuid7(), 'branch_id' => (string) Str::uuid7(),
            'subject_id' => (string) Str::uuid7(), 'class_section_id' => (string) Str::uuid7(), 'category_key' => 'QUIZ', 'grading_period_id' => (string) Str::uuid7(),
            'title' => ['ar' => 'اختبار'], 'max_marks' => '10.00', 'source' => 'MANUAL', 'batch_status' => 'DRAFT',
        ];
    }
}
