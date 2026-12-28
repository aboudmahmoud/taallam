<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\Term;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Term> */
final class TermFactory extends Factory
{
    protected $model = Term::class;

    public function definition(): array
    {
        return ['name' => ['ar' => 'الفصل '.Str::random(6)], 'academic_year_id' => AcademicYear::factory(), 'ordinal' => 1, 'starts_on' => '2026-09-01', 'ends_on' => '2027-01-31'];
    }
}
