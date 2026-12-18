<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\AdmissionStage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<AdmissionStage> */
final class AdmissionStageFactory extends Factory
{
    protected $model = AdmissionStage::class;

    public function definition(): array
    {
        return ['stage_key' => 'k'.Str::lower(Str::random(10)), 'name' => ['ar' => 'مرحلة'], 'ordinal' => 1, 'terminal' => false];
    }
}
