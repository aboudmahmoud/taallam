<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Exam;
use App\Modules\Assessment\Models\ExamQuestion;
use App\Modules\Assessment\Models\ExamSection;
use App\Modules\Assessment\Models\QuestionVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExamQuestion> */
final class ExamQuestionFactory extends Factory
{
    protected $model = ExamQuestion::class;

    public function definition(): array
    {
        return ['exam_id' => Exam::factory(), 'section_id' => ExamSection::factory(), 'question_version_id' => QuestionVersion::factory(), 'marks' => '1.00', 'ordinal' => 1];
    }
}
