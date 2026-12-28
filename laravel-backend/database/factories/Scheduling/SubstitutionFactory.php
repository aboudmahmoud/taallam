<?php

declare(strict_types=1);

namespace Database\Factories\Scheduling;

use App\Modules\Scheduling\Models\Substitution;
use App\Modules\Scheduling\Models\TimetableEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Substitution> */
final class SubstitutionFactory extends Factory
{
    protected $model = Substitution::class;

    public function definition(): array
    {
        return ['reason' => Str::random(24), 'entry_id' => TimetableEntry::factory(), 'on_date' => '2026-09-08', 'substitute_teacher_id' => (string) Str::uuid7()];
    }
}
