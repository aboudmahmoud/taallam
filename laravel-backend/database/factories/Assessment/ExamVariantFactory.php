<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Exam;
use App\Modules\Assessment\Models\ExamVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExamVariant> */
final class ExamVariantFactory extends Factory
{
    protected $model = ExamVariant::class;

    public function definition(): array
    {
        return ['exam_id' => Exam::factory(), 'label' => 'A', 'seed' => 42, 'question_order' => [], 'answer_key' => []];
    }
}
