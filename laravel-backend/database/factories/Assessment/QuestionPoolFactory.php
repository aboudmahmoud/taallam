<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\QuestionPool;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<QuestionPool> */
final class QuestionPoolFactory extends Factory
{
    protected $model = QuestionPool::class;

    public function definition(): array
    {
        return ['subject_id' => (string) Str::uuid7(), 'name' => ['ar' => 'مجموعة']];
    }
}
