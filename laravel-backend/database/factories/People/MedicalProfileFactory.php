<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\MedicalProfile;
use App\Modules\People\Models\Student;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<MedicalProfile> */
final class MedicalProfileFactory extends Factory
{
    protected $model = MedicalProfile::class;

    public function definition(): array
    {
        return ['alert_summary' => Str::random(12), 'student_id' => Student::factory()];
    }
}
