<?php

declare(strict_types=1);

namespace Database\Factories\Academic;

use App\Modules\Academic\Models\CalendarEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CalendarEvent> */
final class CalendarEventFactory extends Factory
{
    protected $model = CalendarEvent::class;

    public function definition(): array
    {
        return ['title' => ['ar' => 'حدث '.Str::random(6)], 'kind' => 'EVENT', 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-01'];
    }
}
