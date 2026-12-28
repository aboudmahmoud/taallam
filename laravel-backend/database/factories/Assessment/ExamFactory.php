<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Exam;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Exam> */
final class ExamFactory extends Factory
{
    protected $model = Exam::class;

    public function definition(): array
    {
        return [
            'branch_id' => (string) Str::uuid7(), 'subject_id' => (string) Str::uuid7(), 'grade_node_id' => (string) Str::uuid7(), 'title' => ['ar' => 'امتحان'],
            'duration_min' => 60, 'mode' => 'PAPER', 'lang' => 'ar', 'status' => 'DRAFT', 'seed' => 42,
        ];
    }
}
