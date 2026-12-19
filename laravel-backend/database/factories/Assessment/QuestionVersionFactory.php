<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Question;
use App\Modules\Assessment\Models\QuestionVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<QuestionVersion> */
final class QuestionVersionFactory extends Factory
{
    protected $model = QuestionVersion::class;

    public function definition(): array
    {
        return ['question_id' => Question::factory(), 'number' => 1, 'type' => 'ESSAY', 'stem' => ['type' => 'doc', 'content' => []], 'options' => [], 'default_marks' => '1.00'];
    }
}
