<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\ClassSection;
use App\Modules\People\Models\Enrollment;
use App\Modules\People\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Enrollment> */
final class EnrollmentFactory extends Factory
{
    protected $model = Enrollment::class;

    public function definition(): array
    {
        return ['reason' => Str::random(12), 'student_id' => Student::factory(), 'academic_year_id' => AcademicYear::factory(), 'class_section_id' => ClassSection::factory(), 'status' => 'ENROLLED', 'enrolled_on' => '2026-09-01'];
    }
}
