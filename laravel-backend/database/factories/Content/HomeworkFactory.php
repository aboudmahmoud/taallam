<?php

declare(strict_types=1);

namespace Database\Factories\Content;

use App\Modules\Content\Models\Homework;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Homework> */
final class HomeworkFactory extends Factory
{
    protected $model = Homework::class;

    public function definition(): array
    {
        return ['teaching_assignment_id' => (string) Str::uuid7(), 'teacher_id' => (string) Str::uuid7(), 'subject_id' => (string) Str::uuid7(), 'branch_id' => (string) Str::uuid7(), 'title' => ['ar' => 'واجب'], 'file_ids' => [], 'due_at' => now()->addDay(), 'max_marks' => '10.00', 'late_policy' => 'ACCEPT'];
    }
}
