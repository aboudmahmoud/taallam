<?php

declare(strict_types=1);

namespace Database\Factories\Scheduling;

use App\Modules\Scheduling\Models\PeriodSlot;
use App\Modules\Scheduling\Models\Timetable;
use App\Modules\Scheduling\Models\TimetableEntry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<TimetableEntry> */
final class TimetableEntryFactory extends Factory
{
    protected $model = TimetableEntry::class;

    public function definition(): array
    {
        return ['teacher_id' => (string) Str::uuid7(), 'timetable_id' => Timetable::factory(), 'period_slot_id' => PeriodSlot::factory(), 'subject_id' => (string) Str::uuid7(), 'class_section_id' => (string) Str::uuid7()];
    }
}
