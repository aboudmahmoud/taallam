<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Student> */
final class StudentFactory extends Factory
{
    protected $model = Student::class;

    public function definition(): array
    {
        return ['student_code' => 'S'.Str::upper(Str::random(10)), 'branch_id' => (string) Str::uuid7(), 'full_name' => ['ar' => 'طالب'], 'birth_date' => '2018-05-01', 'gender' => 'MALE', 'status' => 'ACTIVE'];
    }
}
