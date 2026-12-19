<?php

declare(strict_types=1);

namespace Database\Factories\Curriculum;

use App\Modules\Curriculum\Models\Syllabus;
use App\Modules\Curriculum\Models\SyllabusUnit;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<SyllabusUnit> */
final class SyllabusUnitFactory extends Factory
{
    protected $model = SyllabusUnit::class;

    public function definition(): array
    {
        return ['code' => 'U'.Str::upper(Str::random(10)), 'syllabus_id' => Syllabus::factory(), 'title' => ['ar' => 'وحدة'], 'ordinal' => 1];
    }
}
