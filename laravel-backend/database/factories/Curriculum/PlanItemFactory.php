<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\PlanItem;
use App\Modules\Curriculum\Models\SyllabusLesson;
use App\Modules\Curriculum\Models\TeachingPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PlanItem> */
final class PlanItemFactory extends Factory
{
    protected $model = PlanItem::class;

    public function definition(): array
    {
        return ['ordinal' => random_int(1, 2_000_000_000), 'week_start' => '2026-09-07', 'lesson_id' => SyllabusLesson::factory(), 'plan_id' => TeachingPlan::factory()];
    }
}
