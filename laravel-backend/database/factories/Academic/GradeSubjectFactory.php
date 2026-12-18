<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\GradeSubject;
use App\Modules\Academic\Models\StructureNode;
use App\Modules\Academic\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<GradeSubject> */
final class GradeSubjectFactory extends Factory
{
    protected $model = GradeSubject::class;

    public function definition(): array
    {
        return ['weekly_periods' => random_int(1, 2_000_000_000), 'grade_node_id' => StructureNode::factory(), 'subject_id' => Subject::factory()];
    }
}
