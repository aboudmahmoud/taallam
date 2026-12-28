<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\ElectiveGroup;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ElectiveGroup> */
final class ElectiveGroupFactory extends Factory
{
    protected $model = ElectiveGroup::class;

    public function definition(): array
    {
        return ['subject_id' => (string) Str::uuid7(), 'academic_year_id' => (string) Str::uuid7(), 'name' => ['ar' => 'مجموعة']];
    }
}
