<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Student;
use App\Modules\People\Models\StudentGuardian;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<StudentGuardian> */
final class StudentGuardianFactory extends Factory
{
    protected $model = StudentGuardian::class;

    public function definition(): array
    {
        return ['relation' => 'R'.Str::upper(Str::random(10)), 'student_id' => Student::factory(), 'guardian_id' => Guardian::factory()];
    }
}
