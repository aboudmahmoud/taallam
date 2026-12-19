<?php

declare(strict_types=1);

namespace Database\Factories\Grading;

use App\Modules\Grading\Models\Mark;
use App\Modules\Grading\Models\MarkAmendment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<MarkAmendment> */
final class MarkAmendmentFactory extends Factory
{
    protected $model = MarkAmendment::class;

    public function definition(): array
    {
        return [
            'mark_id' => Mark::factory(), 'new_value' => '8.00', 'reason' => 'خطأ في الرصد', 'actor_id' => (string) Str::uuid7(), 'status' => 'PENDING',
        ];
    }
}
