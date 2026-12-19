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

    /**
     * Whose lessons these are, as Kotlin computed it (Java `String.hashCode` in signed hex), so a cursor issued by either
     * backend stays valid while the target does not change.
     */
    public function fingerprint(): string
    {
        $ids = [...self::sorted($this->branchIds), ...self::sorted($this->classIds), ...self::sorted($this->groupIds)];
        foreach ([$this->teacherId, $this->roomId] as $id) {
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        $h = 0;
        foreach (mb_str_split(implode(',', $ids)) as $ch) {
            // UTF-16 code units; the ids are ASCII.
            $h = (31 * $h + mb_ord($ch)) & 0xFFFFFFFF;
        }
        if ($h >= 0x80000000) {
            return '-'.dechex(0x100000000 - $h);
        }

        return dechex($h);
    }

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

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids, SORT_STRING);

        return $ids;
    }
}
