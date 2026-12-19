<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Sync;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\Calendar\CalendarService;
use App\Modules\Scheduling\Timetables\Lessons;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Sync\SyncCollection;
use App\Platform\Sync\SyncCursor;
use App\Platform\Sync\SyncPage;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use stdClass;

/**
 * Offline timetable (ADR-0006 §6.1, Kotlin `TimetableSync`): the caller's weekly lessons from published timetables. Rows
 * changed after the cursor are sent as items when they are live and the caller's, otherwise as tombstones. The cursor
 * also carries a fingerprint of whose lessons these are, so a change of class or child restarts the sync from the
 * beginning.
 */
final readonly class TimetableSync implements SyncCollection
{
    public function __construct(
        private CalendarService $calendar,
        private Lessons $lessons,
        private AcademicApi $academic,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
    ) {}

    public function name(): string
    {
        return 'timetable';
    }

    public function permission(): string
    {
        return 'scheduling:timetable:view';
    }

    public function pull(?string $since, int $limit): SyncPage
    {
        $target = $this->calendar->target('ME', null, CarbonImmutable::now('UTC')->startOfDay());
        $fingerprint = $target->fingerprint();
        [$seq, $fp] = self::decode($since);
        $from = $fp === $fingerprint ? $seq : 0;
        /** @var list<stdClass> $rows */
        $rows = TenantDB::table('scheduling_timetable_entry', 'e')
            ->join('scheduling_timetable as t', 't.id', '=', 'e.timetable_id')
            ->where('e.change_seq', '>', $from)->orderBy('e.change_seq')->limit($limit + 1)
            ->get([
                'e.id', 'e.change_seq', 'e.deleted_at', 't.deleted_at as t_deleted_at', 't.status', 't.id as timetable_id', 't.effective_from', 't.period_template_id',
                'e.period_slot_id', 'e.class_section_id', 'e.elective_group_id', 'e.subject_id', 'e.teacher_id', 'e.room_id',
            ])->all();
        $page = array_slice($rows, 0, $limit);
        $mine = array_values(array_filter($page, static fn (stdClass $r): bool => $r->deleted_at === null && $r->t_deleted_at === null && $r->status === Lessons::PUBLISHED
            && (($r->class_section_id !== null && in_array($r->class_section_id, $target->classIds, true))
                || ($r->elective_group_id !== null && in_array($r->elective_group_id, $target->groupIds, true))
                || $r->teacher_id === $target->teacherId)));
        $ids = static fn (string $col): array => array_values(array_unique(array_filter(array_map(static fn (stdClass $r): ?string => $r->{$col} === null ? null : (string) $r->{$col}, $mine))));
        $slots = $this->lessons->slotsOf($ids('period_template_id'));
        $subjects = $this->academic->subjects($ids('subject_id'));
        $classes = $this->academic->classes($ids('class_section_id'));
        $groups = $this->curriculum->electiveGroups($ids('elective_group_id'));
        $teachers = $this->people->staff($ids('teacher_id'));
        $rooms = $this->academic->rooms($ids('room_id'));
        $items = [];
        foreach ($mine as $r) {
            $slot = $slots[(string) $r->period_slot_id] ?? null;
            if ($slot === null) {
                continue;
            }
            $class = $r->class_section_id === null ? null : ($classes[$r->class_section_id] ?? null);
            $group = $r->elective_group_id === null ? null : ($groups[$r->elective_group_id] ?? null);
            $items[] = [
                'id' => $r->id, 'timetableId' => $r->timetable_id, 'effectiveFrom' => substr((string) $r->effective_from, 0, 10), 'dayOfWeek' => $slot->day_of_week,
                'periodNo' => $slot->period_no, 'startsAt' => Lessons::hhmm($slot->starts_at), 'endsAt' => Lessons::hhmm($slot->ends_at),
                'subjectId' => $r->subject_id, 'subjectName' => Binding::show(($subjects[$r->subject_id] ?? null)?->name),
                'teacherId' => $r->teacher_id, 'teacherName' => Binding::show(($teachers[$r->teacher_id] ?? null)?->fullName),
                'classSectionId' => $r->class_section_id, 'electiveGroupId' => $r->elective_group_id,
                'groupName' => Binding::show($class->name ?? $group?->name),
                'roomId' => $r->room_id, 'roomName' => $r->room_id === null ? null : Binding::show(($rooms[$r->room_id] ?? null)?->name),
            ];
        }
        $sent = array_column($items, 'id');
        $tombstones = array_values(array_filter(array_map(static fn (stdClass $r): string => (string) $r->id, $page), static fn (string $id): bool => ! in_array($id, $sent, true)));
        $last = $page === [] ? $from : (int) $page[count($page) - 1]->change_seq;

        return new SyncPage($items, $tombstones, SyncCursor::b64("t:{$last}:{$fingerprint}"), count($rows) > $limit);
    }

    /** @return array{int, string|null} */
    private static function decode(?string $cursor): array
    {
        if ($cursor === null || trim($cursor) === '') {
            return [0, null];
        }
        $text = SyncCursor::unb64($cursor);
        $parts = $text === null ? null : explode(':', $text);
        if ($parts === null || count($parts) !== 3 || $parts[0] !== 't' || preg_match('/^-?\d{1,19}$/', $parts[1]) !== 1) {
            throw new DomainProblem('invalid-cursor', 'The sync cursor is not valid');
        }

        return [(int) $parts[1], $parts[2]];
    }
}
