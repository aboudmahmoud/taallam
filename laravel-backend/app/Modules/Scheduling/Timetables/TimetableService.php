<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Timetables;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\Events\TimetablePublished;
use App\Modules\Scheduling\Models\PeriodSlot;
use App\Modules\Scheduling\Models\PeriodTemplate;
use App\Modules\Scheduling\Models\Timetable;
use App\Modules\Scheduling\Models\TimetableEntry;
use App\Platform\Database\ChangeSeq;
use App\Platform\Http\Problems\AccessDeniedProblem;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/**
 * Period templates (R8.1), timetables with entries, conflict detection (R8.2) and publishing (Kotlin `SchedulingService`).
 *
 * @phpstan-type SlotInput array{dayOfWeek: int, periodNo: int, startsAt: string, endsAt: string, isBreak: bool}
 * @phpstan-type EntryInput array{id: string|null, periodSlotId: string, classSectionId: string|null, electiveGroupId: string|null, subjectId: string, teacherId: string, roomId: string|null}
 * @phpstan-type Conflict array{kind: string, severity: string, periodSlotId: string|null, date: string|null, resourceId: string|null, existingEntryId: string|null, message: string}
 */
final readonly class TimetableService
{
    public const array STATUSES = ['DRAFT', 'PUBLISHED', 'ARCHIVED'];

    public function __construct(
        private AcademicApi $academic,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private OutboxWriter $outbox,
        private ScopeResolver $scope,
        private TenantContext $context,
    ) {}

    // ---- period templates (R8.1)

    /** @return list<PeriodTemplate> */
    public function listTemplates(?string $branchId): array
    {
        $this->requireStaffView();
        $q = PeriodTemplate::query();
        if ($branchId !== null) {
            $q->where('branch_id', $branchId);
        }
        $allowed = $this->scope->branches();
        $list = array_values(array_filter($q->get()->all(), static fn (PeriodTemplate $t): bool => $allowed === null || in_array($t->branch_id, $allowed, true)));
        usort($list, static fn (PeriodTemplate $a, PeriodTemplate $b): int => strcmp($a->name['ar'] ?? '', $b->name['ar'] ?? ''));

        return $list;
    }

    /**
     * @param  array<string, string>  $name
     * @param  list<SlotInput>  $slots
     */
    public function createTemplate(string $branchId, array $name, array $slots): PeriodTemplate
    {
        $this->scope->requireBranch($branchId);
        if ($slots === []) {
            throw new DomainProblem('slots-required', 'Add at least one period');
        }
        $parsed = [];
        foreach ($slots as $s) {
            if ($s['dayOfWeek'] < 1 || $s['dayOfWeek'] > 7) {
                throw new DomainProblem('invalid-day', 'dayOfWeek is 1 (Monday) to 7 (Sunday)');
            }
            $from = self::time($s['startsAt']);
            $to = self::time($s['endsAt']);
            if ($to <= $from) {
                throw new DomainProblem('invalid-period', "Period {$s['periodNo']} ends before it starts");
            }
            $parsed[] = [...$s, 'startsAt' => $from, 'endsAt' => $to];
        }
        $seen = [];
        foreach ($parsed as $s) {
            $key = $s['dayOfWeek'].'|'.$s['periodNo'];
            if (isset($seen[$key])) {
                throw new DomainProblem('duplicate-period', "Period {$s['periodNo']} appears twice on day {$s['dayOfWeek']}");
            }
            $seen[$key] = true;
        }
        $byDay = [];
        foreach ($parsed as $s) {
            $byDay[$s['dayOfWeek']][] = $s;
        }
        foreach ($byDay as $day => $list) {
            usort($list, static fn (array $a, array $b): int => $a['startsAt'] <=> $b['startsAt']);
            for ($i = 1, $n = count($list); $i < $n; $i++) {
                if ($list[$i]['startsAt'] < $list[$i - 1]['endsAt']) {
                    throw new DomainProblem('overlapping-periods', "Periods {$list[$i - 1]['periodNo']} and {$list[$i]['periodNo']} overlap on day {$day}");
                }
            }
        }

        return TenantDB::transaction(static function () use ($branchId, $name, $parsed): PeriodTemplate {
            $t = PeriodTemplate::query()->create(['branch_id' => $branchId, 'name' => $name]);
            foreach ($parsed as $s) {
                PeriodSlot::query()->create([
                    'template_id' => $t->id, 'day_of_week' => $s['dayOfWeek'], 'period_no' => $s['periodNo'], 'starts_at' => $s['startsAt'].':00',
                    'ends_at' => $s['endsAt'].':00', 'is_break' => $s['isBreak'],
                ]);
            }

            return $t;
        });
    }

    /**
     * Slots of a template by day and start.
     *
     * @return list<PeriodSlot>
     */
    public function slotsOfTemplate(string $templateId): array
    {
        $list = PeriodSlot::query()->where('template_id', $templateId)->get()->all();
        usort($list, static fn (PeriodSlot $a, PeriodSlot $b): int => [$a->day_of_week, $a->starts_at] <=> [$b->day_of_week, $b->starts_at]);

        return $list;
    }

    private static function time(string $s): string
    {
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s) !== 1) {
            throw new DomainProblem('invalid-time', 'Times look like 08:00');
        }

        return $s;
    }

    // ---- timetables

    /** @return list<Timetable> */
    public function listTimetables(?string $branchId, ?string $yearId): array
    {
        $this->requireStaffView();
        $q = Timetable::query();
        if ($branchId !== null) {
            $q->where('branch_id', $branchId);
        }
        if ($yearId !== null) {
            $q->where('academic_year_id', $yearId);
        }
        $allowed = $this->scope->branches();

        return array_values(array_filter(
            $q->orderByDesc('effective_from')->latest()->get()->all(),
            static fn (Timetable $t): bool => $allowed === null || in_array($t->branch_id, $allowed, true),
        ));
    }

    public function createTimetable(string $branchId, string $yearId, ?string $termId, string $templateId, CarbonImmutable $effectiveFrom): Timetable
    {
        $this->scope->requireBranch($branchId);
        $year = $this->academic->year($yearId) ?? throw new NotFoundProblem('AcademicYear', $yearId);
        if ($year->branchId !== $branchId) {
            throw new DomainProblem('branch-mismatch', 'The academic year belongs to another branch');
        }
        if ($year->status === 'CLOSED') {
            throw new ConflictProblem('year-closed', 'The academic year is closed');
        }
        $template = PeriodTemplate::query()->find($templateId) ?? throw new NotFoundProblem('PeriodTemplate', $templateId);
        if ($template->branch_id !== $branchId) {
            throw new DomainProblem('branch-mismatch', 'The period template belongs to another branch');
        }
        if ($termId !== null) {
            $term = $this->academic->term($termId) ?? throw new NotFoundProblem('Term', $termId);
            if ($term->academicYearId !== $year->id) {
                throw new DomainProblem('term-mismatch', 'The term belongs to another year');
            }
        }
        if ($effectiveFrom->lt($year->startsOn) || $effectiveFrom->gt($year->endsOn)) {
            throw new DomainProblem('outside-year', 'effectiveFrom must fall inside the academic year');
        }

        return Timetable::query()->create([
            'branch_id' => $branchId, 'academic_year_id' => $year->id, 'term_id' => $termId, 'period_template_id' => $template->id,
            'status' => 'DRAFT', 'effective_from' => $effectiveFrom->toDateString(),
        ]);
    }

    public function timetable(string $id): Timetable
    {
        $t = Timetable::query()->find($id) ?? throw new NotFoundProblem('Timetable', $id);
        $this->scope->requireBranch($t->branch_id);

        return $t;
    }

    /** @return list<TimetableEntry> */
    public function listEntries(string $timetableId): array
    {
        $this->requireStaffView();

        return array_values(TimetableEntry::query()->where('timetable_id', $this->timetable($timetableId)->id)->orderBy('id')->get()->all());
    }

    /** @param EntryInput $d */
    public function addEntry(string $timetableId, array $d): TimetableEntry
    {
        return TenantDB::transaction(function () use ($timetableId, $d): TimetableEntry {
            $t = $this->timetable($timetableId);
            if ($t->status === 'ARCHIVED') {
                throw new ConflictProblem('timetable-archived', 'An archived timetable cannot change');
            }
            $this->validateReferences($t, $d);
            self::refuse($this->conflictsAmong($t, [$d], $this->existing($t)));

            return TimetableEntry::query()->create([
                'timetable_id' => $t->id, 'period_slot_id' => $d['periodSlotId'], 'class_section_id' => $d['classSectionId'], 'elective_group_id' => $d['electiveGroupId'],
                'subject_id' => $d['subjectId'], 'teacher_id' => $d['teacherId'], 'room_id' => $d['roomId'],
            ]);
        });
    }

    public function removeEntry(string $timetableId, string $entryId): void
    {
        TenantDB::transaction(function () use ($timetableId, $entryId): void {
            $t = $this->timetable($timetableId);
            if ($t->status === 'ARCHIVED') {
                throw new ConflictProblem('timetable-archived', 'An archived timetable cannot change');
            }
            $e = TimetableEntry::query()->where('timetable_id', $t->id)->find($entryId) ?? throw new NotFoundProblem('TimetableEntry', $entryId);
            $e->delete();
        });
    }

    /**
     * Dry run (R8.2): conflicts the candidates would cause against the timetable and among themselves.
     *
     * @param  list<EntryInput>  $candidates
     * @return list<Conflict>
     */
    public function checkConflicts(string $timetableId, array $candidates): array
    {
        $t = $this->timetable($timetableId);
        foreach ($candidates as $c) {
            $this->validateReferences($t, $c);
        }

        return $this->conflictsAmong($t, $candidates, $this->existing($t));
    }

    public function publish(string $timetableId): Timetable
    {
        return TenantDB::transaction(function () use ($timetableId): Timetable {
            $t = $this->timetable($timetableId);
            if ($t->status === Lessons::PUBLISHED) {
                return $t;
            }
            if ($t->status === 'ARCHIVED') {
                throw new ConflictProblem('timetable-archived', 'An archived timetable cannot be published');
            }
            $all = $this->existing($t);
            if ($all === []) {
                throw new DomainProblem('timetable-empty', 'Add lessons before publishing');
            }
            self::refuse($this->conflictsAmong($t, $all, []));
            // A timetable that would never take effect (same branch and year, starting on or after this one) is superseded.
            $old = Timetable::query()->where('branch_id', $t->branch_id)->where('academic_year_id', $t->academic_year_id)->where('status', Lessons::PUBLISHED)
                ->where('id', '<>', $t->id)->where('effective_from', '>=', $t->effective_from->toDateString())->get();
            foreach ($old as $o) {
                $o->status = 'ARCHIVED';
                $o->save();
                self::touchEntries($o->id); // devices receive tombstones for its lessons
            }
            $t->status = Lessons::PUBLISHED;
            $t->published_at = CarbonImmutable::now();
            $t->save();
            self::touchEntries($t->id);
            $this->outbox->record(new TimetablePublished($this->context->tenantId(), $t->id, $t->branch_id, $t->effective_from));

            return $t;
        });
    }

    private static function touchEntries(string $timetableId): void
    {
        ChangeSeq::touch(TenantDB::table('scheduling_timetable_entry')->where('timetable_id', $timetableId), ['updated_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.u')]);
    }

    /** @param list<Conflict> $conflicts */
    private static function refuse(array $conflicts): void
    {
        $errors = array_values(array_filter($conflicts, static fn (array $c): bool => $c['severity'] === 'ERROR'));
        if ($errors !== []) {
            throw new ConflictProblem('schedule-conflict', $errors[0]['message'], ['conflicts' => $errors]);
        }
    }

    /** @return list<EntryInput> */
    private function existing(Timetable $t): array
    {
        return array_map(self::input(...), array_values(TimetableEntry::query()->where('timetable_id', $t->id)->orderBy('id')->get()->all()));
    }

    /** @return EntryInput */
    private static function input(TimetableEntry $e): array
    {
        return [
            'id' => $e->id, 'periodSlotId' => $e->period_slot_id, 'classSectionId' => $e->class_section_id, 'electiveGroupId' => $e->elective_group_id,
            'subjectId' => $e->subject_id, 'teacherId' => $e->teacher_id, 'roomId' => $e->room_id,
        ];
    }

    /** @param EntryInput $d */
    private function validateReferences(Timetable $t, array $d): void
    {
        $slot = PeriodSlot::query()->find($d['periodSlotId']);
        if ($slot === null || $slot->template_id !== $t->period_template_id) {
            throw new DomainProblem('invalid-slot', "The period does not belong to this timetable's template");
        }
        if ($slot->is_break) {
            throw new DomainProblem('break-slot', 'No lessons in a break');
        }
        if (($d['classSectionId'] === null) === ($d['electiveGroupId'] === null)) {
            throw new DomainProblem('target-required', 'Give exactly one of classSectionId or electiveGroupId');
        }
        if ($d['classSectionId'] !== null) {
            $c = $this->academic->classInfo($d['classSectionId']) ?? throw new NotFoundProblem('ClassSection', $d['classSectionId']);
            if ($c->academicYearId !== $t->academic_year_id) {
                throw new DomainProblem('year-mismatch', 'The class belongs to another academic year');
            }
        }
        if ($d['electiveGroupId'] !== null) {
            $g = $this->curriculum->electiveGroups([$d['electiveGroupId']])[$d['electiveGroupId']] ?? throw new NotFoundProblem('ElectiveGroup', $d['electiveGroupId']);
            if ($g->academicYearId !== $t->academic_year_id) {
                throw new DomainProblem('year-mismatch', 'The elective group belongs to another academic year');
            }
        }
        $this->academic->subject($d['subjectId']) ?? throw new NotFoundProblem('Subject', $d['subjectId']);
        $teacher = $this->people->staff([$d['teacherId']])[$d['teacherId']] ?? throw new NotFoundProblem('Staff', $d['teacherId']);
        if ($teacher->branchId !== $t->branch_id) {
            throw new DomainProblem('branch-mismatch', 'The teacher works in another branch');
        }
        if ($d['roomId'] !== null) {
            $room = $this->academic->rooms([$d['roomId']])[$d['roomId']] ?? throw new NotFoundProblem('Room', $d['roomId']);
            if ($room->branchId !== $t->branch_id) {
                throw new DomainProblem('branch-mismatch', 'The room is in another branch');
            }
        }
    }

    /**
     * Checks each candidate against `$existing` plus the candidates before it. Hard: the same teacher, room, class or
     * elective group twice in a slot, or a class lesson while some of its students are in an elective in that slot.
     * Soft: a teacher over the daily maximum, a room smaller than the class.
     *
     * @param  list<EntryInput>  $candidates
     * @param  list<EntryInput>  $existing
     * @return list<Conflict>
     */
    private function conflictsAmong(Timetable $t, array $candidates, array $existing): array
    {
        $slotById = PeriodSlot::query()->where('template_id', $t->period_template_id)->get()->keyBy('id')->all();
        $all = [...$existing, ...$candidates];
        $groupIds = array_values(array_unique(array_filter(array_column($all, 'electiveGroupId'))));
        $members = $this->curriculum->electiveMembers($groupIds, $t->effective_from);
        $memberClasses = $this->people->currentClasses(array_values(array_unique(array_merge([], ...array_values($members)))));
        $groupClasses = array_map(static fn (array $ids): array => array_values(array_unique(array_filter(array_map(static fn (string $s): ?string => $memberClasses[$s] ?? null, $ids)))), $members);
        $classIds = array_values(array_unique(array_filter(array_column($all, 'classSectionId'))));
        $enrolled = array_map(count(...), $this->people->rosters($classIds, $t->effective_from));
        $rooms = $this->academic->rooms(array_values(array_unique(array_filter(array_column($all, 'roomId')))));
        $staff = $this->people->staff(array_values(array_unique(array_column($all, 'teacherId'))));
        $classes = $this->academic->classes($classIds);
        $max = (int) config('taallam.scheduling.teacher_max_daily', 7);

        $result = [];
        $pool = $existing;
        foreach ($candidates as $c) {
            $slot = $slotById[$c['periodSlotId']] ?? null;
            if (! $slot instanceof PeriodSlot) {
                continue;
            }
            $same = array_values(array_filter($pool, static fn (array $o): bool => $o['periodSlotId'] === $c['periodSlotId'] && ($o['id'] === null || $o['id'] !== $c['id'])));
            $hard = static function (string $kind, ?string $resource, array $other, string $message) use (&$result, $c): void {
                $result[] = ['kind' => $kind, 'severity' => 'ERROR', 'periodSlotId' => $c['periodSlotId'], 'date' => null, 'resourceId' => $resource, 'existingEntryId' => $other['id'], 'message' => $message];
            };
            $where = "day {$slot->day_of_week} period {$slot->period_no}";
            $teacherName = $staff[$c['teacherId']]->fullName['ar'] ?? 'The teacher';
            if (($o = array_find($same, static fn (array $o): bool => $o['teacherId'] === $c['teacherId'])) !== null) {
                $hard('TEACHER', $c['teacherId'], $o, "{$teacherName} already teaches in {$where}");
            }
            if ($c['roomId'] !== null && ($o = array_find($same, static fn (array $o): bool => $o['roomId'] === $c['roomId'])) !== null) {
                $hard('ROOM', $c['roomId'], $o, 'Room '.($rooms[$c['roomId']]->code ?? $c['roomId'])." is already used in {$where}");
            }
            if ($c['classSectionId'] !== null) {
                $cid = $c['classSectionId'];
                if (($o = array_find($same, static fn (array $o): bool => $o['classSectionId'] === $cid)) !== null) {
                    $hard('CLASS', $cid, $o, ($classes[$cid]->name['ar'] ?? 'The class')." already has a lesson in {$where}");
                }
                if (($o = array_find($same, static fn (array $o): bool => $o['electiveGroupId'] !== null && in_array($cid, $groupClasses[$o['electiveGroupId']] ?? [], true))) !== null) {
                    $hard('CLASS', $cid, $o, 'Students of '.($classes[$cid]->name['ar'] ?? 'the class')." are in an elective in {$where}");
                }
            }
            if ($c['electiveGroupId'] !== null) {
                $gid = $c['electiveGroupId'];
                if (($o = array_find($same, static fn (array $o): bool => $o['electiveGroupId'] === $gid)) !== null) {
                    $hard('CLASS', $gid, $o, "The elective group already has a lesson in {$where}");
                }
                $busy = $groupClasses[$gid] ?? [];
                if (($o = array_find($same, static fn (array $o): bool => $o['classSectionId'] !== null && in_array($o['classSectionId'], $busy, true))) !== null) {
                    $hard('CLASS', $o['classSectionId'], $o, "Some elective students have a class lesson in {$where}");
                }
            }
            $daily = count(array_filter($pool, static fn (array $e): bool => $e['teacherId'] === $c['teacherId'] && ($slotById[$e['periodSlotId']] ?? null)?->day_of_week === $slot->day_of_week)) + 1;
            if ($daily > $max) {
                $result[] = ['kind' => 'TEACHER_MAX_DAILY', 'severity' => 'WARNING', 'periodSlotId' => $c['periodSlotId'], 'date' => null, 'resourceId' => $c['teacherId'], 'existingEntryId' => null,
                    'message' => "{$teacherName} would teach {$daily} periods on day {$slot->day_of_week} (maximum {$max})"];
            }
            $capacity = $c['roomId'] === null ? null : ($rooms[$c['roomId']]->capacity ?? null);
            $size = $c['classSectionId'] !== null ? ($enrolled[$c['classSectionId']] ?? null) : ($c['electiveGroupId'] !== null && isset($members[$c['electiveGroupId']]) ? count($members[$c['electiveGroupId']]) : null);
            if ($capacity !== null && $size !== null && $size > $capacity) {
                $result[] = ['kind' => 'ROOM_CAPACITY', 'severity' => 'WARNING', 'periodSlotId' => $c['periodSlotId'], 'date' => null, 'resourceId' => $c['roomId'], 'existingEntryId' => null,
                    'message' => 'Room '.($rooms[(string) $c['roomId']]->code ?? '')." seats {$capacity} but the group has {$size} students"];
            }
            $pool[] = $c;
        }

        return $result;
    }

    /** Full timetables are for staff; parents and students read their own calendar instead. */
    private function requireStaffView(): void
    {
        if (in_array($this->context->require()->scope->kind, [AccessScope::CHILDREN, AccessScope::SELF, AccessScope::NONE], true)) {
            throw new AccessDeniedProblem('scheduling:timetable:view');
        }
    }
}
