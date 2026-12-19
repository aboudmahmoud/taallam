<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Exam;
use App\Modules\Assessment\Models\ExamSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ExamSection> */
final class ExamSectionFactory extends Factory
{
    protected $model = ExamSection::class;

    public function definition(): array
    {
        return ['exam_id' => Exam::factory(), 'title' => ['ar' => 'السؤال الأول'], 'ordinal' => 1];
    }
}
