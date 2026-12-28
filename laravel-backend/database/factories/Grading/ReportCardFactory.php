<?php

declare(strict_types=1);

namespace Database\Factories\Grading;

use App\Modules\Grading\Models\ReportCard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ReportCard> */
final class ReportCardFactory extends Factory
{
    protected $model = ReportCard::class;

    public function definition(): array
    {
        return [
            'student_id' => (string) Str::uuid7(), 'grading_period_id' => (string) Str::uuid7(), 'revision' => 1, 'file_id' => (string) Str::uuid7(),
            'locale' => 'ar', 'release_at' => CarbonImmutable::now('UTC'),
        ];
    }
}
