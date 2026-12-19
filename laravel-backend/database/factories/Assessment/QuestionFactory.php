<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Question;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Question> */
final class QuestionFactory extends Factory
{
    protected $model = Question::class;

    public function definition(): array
    {
        return ['subject_id' => (string) Str::uuid7(), 'type' => 'ESSAY', 'difficulty' => 3, 'default_marks' => '1.00', 'lang' => 'ar', 'tags' => [], 'status' => 'DRAFT', 'source' => 'MANUAL', 'search_text' => ''];
    }
}
