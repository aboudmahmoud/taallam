<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Calendar;

use App\Modules\Scheduling\Api\Lesson;

/** Whose calendar: the lessons of these classes, elective groups, teacher or room, in these branches (Kotlin `CalendarTarget`). */
final readonly class CalendarTarget
{
    /**
     * @param  list<string>  $branchIds
     * @param  list<string>  $classIds
     * @param  list<string>  $groupIds
     */
    public function __construct(
        public array $branchIds,
        public array $classIds = [],
        public array $groupIds = [],
        public ?string $teacherId = null,
        public ?string $roomId = null,
    ) {}

    public function teacherView(): bool
    {
        return $this->teacherId !== null || $this->roomId !== null;
    }

    public function matches(Lesson $l): bool
    {
        return ($l->classSectionId !== null && in_array($l->classSectionId, $this->classIds, true))
            || ($l->electiveGroupId !== null && in_array($l->electiveGroupId, $this->groupIds, true))
            || ($this->teacherId !== null && $l->teacherId === $this->teacherId)
            || ($this->roomId !== null && $l->roomId === $this->roomId);
    }
}
