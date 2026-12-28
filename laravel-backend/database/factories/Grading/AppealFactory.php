<?php

declare(strict_types=1);

namespace Database\Factories\Grading;

use App\Modules\Grading\Models\Appeal;
use App\Modules\Grading\Models\Mark;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Appeal> */
final class AppealFactory extends Factory
{
    protected $model = Appeal::class;

    public function definition(): array
    {
        return [
            'mark_id' => Mark::factory(),
            'assessment_id' => fn (array $a): string => Mark::query()->whereKey($a['mark_id'])->firstOrFail()->assessment_id,
            'student_id' => fn (array $a): string => Mark::query()->whereKey($a['mark_id'])->firstOrFail()->student_id,
            'original_value' => '7.00', 'reason' => 'أرجو إعادة تصحيح الورقة', 'fee_minor' => 0, 'currency' => 'EGP', 'status' => 'SUBMITTED',
            'remarker_ids' => [], 'history' => [], 'filed_by' => (string) Str::uuid7(),
        ];
    }
}
