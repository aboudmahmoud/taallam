<?php

declare(strict_types=1);

namespace App\Modules\Scheduling;

use App\Modules\Scheduling\Api\Lesson;
use App\Modules\Scheduling\Api\SchoolDay;
use App\Modules\Scheduling\Timetables\Lessons;
use Carbon\CarbonImmutable;

/** Public interface of the scheduling module (M8) for attendance, calendar consumers and tutoring (Kotlin `SchedulingApi`). */
final readonly class SchedulingApi
{
    public function __construct(private Lessons $lessons) {}

    /**
     * Lessons of a class on `$day` (its own lessons; elective lessons belong to their groups).
     *
     * @return list<Lesson>
     */
    public function lessonsOfClass(string $classSectionId, CarbonImmutable $day): array
    {
        return $this->lessons->ofClass($classSectionId, $day);
    }

    /**
     * Lessons a teacher gives on `$day`, including substitutions they cover and excluding those covered by someone else.
     *
     * @return list<Lesson>
     */
    public function lessonsOfTeacher(string $teacherId, CarbonImmutable $day): array
    {
        return $this->lessons->ofTeacher($teacherId, $day);
    }

    /** The lesson of timetable entry `$entryId` on `$day`, or null when it is not taught that day. */
    public function lesson(string $entryId, CarbonImmutable $day): ?Lesson
    {
        return $this->lessons->lesson($entryId, $day);
    }

    /** First start and last end of the lesson periods of `$branchId` on `$day`, or null when it is not a school day. */
    public function schoolDay(string $branchId, CarbonImmutable $day): ?SchoolDay
    {
        return $this->lessons->schoolDay($branchId, $day);
    }
}
