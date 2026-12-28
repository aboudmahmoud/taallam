<?php

declare(strict_types=1);

namespace Database\Factories\Grading;

use App\Modules\Grading\Models\GradingScheme;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<GradingScheme> */
final class GradingSchemeFactory extends Factory
{
    protected $model = GradingScheme::class;

    public function definition(): array
    {
        return [
            'academic_year_id' => (string) Str::uuid7(), 'scale_kind' => 'PERCENT', 'pass_threshold' => '50.00', 'rounding' => 'HALF_UP', 'decimals' => 2,
            'rank_method' => 'COMPETITION', 'absent_policy' => 'ZERO', 'excused_policy' => 'EXCLUDE',
            'categories' => [['key' => 'FINAL', 'name' => ['ar' => 'نهائي', 'en' => 'Final'], 'weight' => 100, 'aggregation' => 'AVERAGE', 'n' => null]], 'bands' => [],
        ];
    }
}
