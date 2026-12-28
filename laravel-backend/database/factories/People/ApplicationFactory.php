<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\AdmissionStage;
use App\Modules\People\Models\Application;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Application> */
final class ApplicationFactory extends Factory
{
    protected $model = Application::class;

    public function definition(): array
    {
        return ['number' => 'APP-'.Str::upper(Str::random(10)), 'branch_id' => (string) Str::uuid7(), 'academic_year_id' => (string) Str::uuid7(), 'target_grade_node_id' => (string) Str::uuid7(), 'applicant_enc' => 'x', 'applicant_name' => ['ar' => 'متقدم'], 'guardian_enc' => 'x', 'guardian_phone' => '+201000000000', 'stage_id' => AdmissionStage::factory(), 'status' => 'OPEN', 'submitted_at' => now('UTC')];
    }
}
