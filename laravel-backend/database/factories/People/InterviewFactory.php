<?php

declare(strict_types=1);

namespace Database\Factories\People;

use App\Modules\People\Models\Application;
use App\Modules\People\Models\Interview;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Interview> */
final class InterviewFactory extends Factory
{
    protected $model = Interview::class;

    public function definition(): array
    {
        return ['notes' => Str::random(12), 'application_id' => Application::factory(), 'at' => now('UTC'), 'interviewer_id' => (string) Str::uuid7(), 'result' => 'PENDING'];
    }
}
