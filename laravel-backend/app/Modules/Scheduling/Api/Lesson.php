<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Api;

/** One lesson on a date, from the published timetable with that day's substitution applied (Kotlin `Lesson`). Times are HH:MM. */
final readonly class Lesson
{
    public function __construct(
        public string $entryId,
        public int $periodNo,
        public string $startsAt,
        public string $endsAt,
        public string $subjectId,
        /** Who teaches it on that date: the substitute when there is one. */
        public string $teacherId,
        public string $regularTeacherId,
        public ?string $classSectionId,
        public ?string $electiveGroupId,
        public ?string $roomId,
        public ?string $substitutionId,
    ) {}
}
