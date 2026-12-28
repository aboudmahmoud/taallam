<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\AcademicYear;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<AcademicYear> */
final class AcademicYearFactory extends Factory
{
    protected $model = AcademicYear::class;

    public function definition(): array
    {
        return ['branch_id' => (string) Str::uuid7(), 'name' => ['ar' => '2026/2027'], 'starts_on' => '2026-09-01', 'ends_on' => '2027-06-30', 'status' => 'PLANNED'];
    }
}
