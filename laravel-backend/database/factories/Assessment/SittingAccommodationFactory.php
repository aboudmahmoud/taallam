<?php

declare(strict_types=1);

namespace Database\Factories\Assessment;

use App\Modules\Assessment\Models\Sitting;
use App\Modules\Assessment\Models\SittingAccommodation;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SittingAccommodation> */
final class SittingAccommodationFactory extends Factory
{
    protected $model = SittingAccommodation::class;

    public function definition(): array
    {
        return ['sitting_id' => Sitting::factory(), 'student_id' => (string) Str::uuid7(), 'extra_minutes' => 10];
    }
}
