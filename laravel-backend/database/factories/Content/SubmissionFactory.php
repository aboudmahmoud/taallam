<?php

declare(strict_types=1);

namespace Database\Factories\Content;

use App\Modules\Content\Models\Homework;
use App\Modules\Content\Models\Submission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Submission> */
final class SubmissionFactory extends Factory
{
    protected $model = Submission::class;

    public function definition(): array
    {
        return ['homework_id' => Homework::factory(), 'student_id' => (string) Str::uuid7(), 'text' => 'إجابة', 'file_ids' => [], 'submitted_at' => now(), 'late' => false, 'status' => 'SUBMITTED'];
    }
}
