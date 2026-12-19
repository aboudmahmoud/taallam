<?php

declare(strict_types=1);

namespace Database\Factories\Grading;

use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\Mark;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Mark> */
final class MarkFactory extends Factory
{
    protected $model = Mark::class;

    public function definition(): array
    {
        return [
            'assessment_id' => GradedAssessment::factory(), 'student_id' => (string) Str::uuid7(), 'value' => '7.00', 'source' => 'MANUAL',
        ];
    }
}
