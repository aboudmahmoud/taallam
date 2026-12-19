<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Timetables;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\CalendarEventInfo;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\Api\Lesson;
use App\Modules\Scheduling\Api\SchoolDay;
use App\Modules\Scheduling\Models\PeriodSlot;
use App\Modules\Scheduling\Models\Substitution;
use App\Modules\Scheduling\Models\Timetable;
use App\Modules\Scheduling\Models\TimetableEntry;
use Carbon\CarbonImmutable;

/** The timetable in effect on a date and its lessons with substitutions applied (Kotlin `SchedulingService`, SchedulingApi part). */
final readonly class Lessons
{
    public const string PUBLISHED = 'PUBLISHED';

    public function __construct(private AcademicApi $academic, private PeopleApi $people) {}

    public static function hhmm(string $time): string
    {
        return substr($time, 0, 5);
    }

    /** The published timetable in effect for `$branchId` on `$day`: the latest one started by then, inside its year (and term). */
    public function inEffect(string $branchId, CarbonImmutable $day): ?Timetable
    {
        $best = null;
        $list = Timetable::query()->where('branch_id', $branchId)->where('status', self::PUBLISHED)->where('effective_from', '<=', $day->toDateString())->get();
        foreach ($list as $t) {
            $year = $this->academic->year($t->academic_year_id);
            $term = $t->term_id === null ? null : $this->academic->term($t->term_id);
            if ($year === null || $day->lt($year->startsOn) || $day->gt($year->endsOn)) {
                continue;
            }
            if ($term !== null && ($day->lt($term->startsOn) || $day->gt($term->endsOn))) {
                continue;
            }
            if (! $best instanceof Timetable || self::later($t, $best)) {
                $best = $t;
            }
        }

        return $best;
    }

    public function isHoliday(string $branchId, CarbonImmutable $day): bool
    {
        return array_any($this->academic->events($branchId, $day, $day), static fn (CalendarEventInfo $e): bool => $e->kind === 'HOLIDAY');
    }

    /**
     * Every lesson of the timetable on `$day` with substitutions applied (none on holidays), by start time.
     *
     * @return list<Lesson>
     */
    public function inTimetable(Timetable $t, CarbonImmutable $day): array
    {
        if ($this->isHoliday($t->branch_id, $day)) {
            return [];
        }
        $daySlots = PeriodSlot::query()->where('template_id', $t->period_template_id)->where('day_of_week', $day->dayOfWeekIso)->where('is_break', false)->get()->keyBy('id');
        if ($daySlots->isEmpty()) {
            return [];
        }
        $subs = Substitution::query()->where('on_date', $day->toDateString())->get()->keyBy('entry_id');
        $out = [];
        foreach (TimetableEntry::query()->where('timetable_id', $t->id)->whereIn('period_slot_id', $daySlots->keys()->all())->orderBy('id')->get() as $e) {
            /** @var PeriodSlot $slot */
            $slot = $daySlots[$e->period_slot_id];
            /** @var Substitution|null $s */
            $s = $subs[$e->id] ?? null;
            $out[] = new Lesson(
                $e->id, $slot->period_no, self::hhmm($slot->starts_at), self::hhmm($slot->ends_at), $e->subject_id, $s->substitute_teacher_id ?? $e->teacher_id, $e->teacher_id,
                $e->class_section_id, $e->elective_group_id, $s === null ? $e->room_id : ($s->room_id ?? $e->room_id), $s?->id,
            );
        }
        usort($out, static fn (Lesson $a, Lesson $b): int => $a->startsAt <=> $b->startsAt);

        return $out;
    }

    /** @return list<Lesson> */
    public function ofBranch(string $branchId, CarbonImmutable $day): array
    {
        $t = $this->inEffect($branchId, $day);

        return $t instanceof Timetable ? $this->inTimetable($t, $day) : [];
    }

    /** @return list<Lesson> */
    public function ofClass(string $classSectionId, CarbonImmutable $day): array
    {
        $c = $this->academic->classInfo($classSectionId);

        return $c === null ? [] : array_values(array_filter($this->ofBranch($c->branchId, $day), static fn (Lesson $l): bool => $l->classSectionId === $classSectionId));
    }

    /** @return list<Lesson> */
    public function ofTeacher(string $teacherId, CarbonImmutable $day): array
    {
        $staff = $this->people->staff([$teacherId])[$teacherId] ?? null;

        return $staff === null ? [] : array_values(array_filter($this->ofBranch($staff->branchId, $day), static fn (Lesson $l): bool => $l->teacherId === $teacherId));
    }

    public function lesson(string $entryId, CarbonImmutable $day): ?Lesson
    {
        $e = TimetableEntry::query()->find($entryId);
        $t = $e === null ? null : Timetable::query()->withTrashed()->find($e->timetable_id);
        if ($t === null) {
            return null;
        }

        return array_find($this->ofBranch($t->branch_id, $day), static fn (Lesson $l): bool => $l->entryId === $entryId);
    }

    public function schoolDay(string $branchId, CarbonImmutable $day): ?SchoolDay
    {
        $t = $this->inEffect($branchId, $day);
        if (! $t instanceof Timetable || $this->isHoliday($branchId, $day)) {
            return null;
        }
        $slots = PeriodSlot::query()->where('template_id', $t->period_template_id)->where('day_of_week', $day->dayOfWeekIso)->where('is_break', false)->get();
        if ($slots->isEmpty()) {
            return null;
        }

        return new SchoolDay(self::hhmm((string) $slots->min('starts_at')), self::hhmm((string) $slots->max('ends_at')));
    }

    /**
     * Slots by id across templates (calendar and sync need times).
     *
     * @param  list<string>  $templateIds
     * @return array<string, PeriodSlot>
     */
    public function slotsOf(array $templateIds): array
    {
        return $templateIds === [] ? [] : PeriodSlot::query()->whereIn('template_id', array_values(array_unique($templateIds)))->get()->keyBy('id')->all();
    }

    private static function later(Timetable $a, Timetable $b): bool
    {
        $c = $a->effective_from->toDateString() <=> $b->effective_from->toDateString();
        if ($c !== 0) {
            return $c > 0;
        }

        return ($a->published_at?->format('Y-m-d H:i:s.u') ?? '') > ($b->published_at?->format('Y-m-d H:i:s.u') ?? '');
    }
}
