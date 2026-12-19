<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Timetables;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\Api\Lesson;
use App\Modules\Scheduling\Models\PeriodSlot;
use App\Modules\Scheduling\Models\Substitution;
use App\Modules\Scheduling\Models\Timetable;
use App\Modules\Scheduling\Models\TimetableEntry;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/**
 * Substitutions (R8.3, Kotlin `SchedulingService`): another teacher (and room) for one lesson on one date, checked
 * against the substitute's own lessons and the room's use, and announced to the substitute.
 *
 * @phpstan-import-type Conflict from TimetableService
 */
final readonly class SubstitutionService
{
    public function __construct(
        private TimetableService $timetables,
        private Lessons $lessons,
        private AcademicApi $academic,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private NotificationApi $notifications,
        private ScopeResolver $scope,
        private TenantContext $context,
    ) {}

    /** @return list<Substitution> */
    public function list(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $start = $from ?? CarbonImmutable::now('UTC')->startOfDay();
        $end = $to ?? $start->addDays(30);
        if ($end->lt($start) || $start->addDays(366)->lt($end)) {
            throw new DomainProblem('invalid-range', 'Give a range of at most one year');
        }
        $list = Substitution::query()->whereBetween('on_date', [$start->toDateString(), $end->toDateString()])->oldest('on_date')->orderBy('id')->get()->all();
        $entries = $list === [] ? [] : TimetableEntry::query()->withTrashed()->whereIn('id', array_values(array_unique(array_map(static fn (Substitution $s): string => $s->entry_id, $list))))->get()->keyBy('id')->all();
        $timetables = $entries === [] ? [] : Timetable::query()->withTrashed()->whereIn('id', array_values(array_unique(array_map(static fn (TimetableEntry $e): string => $e->timetable_id, $entries))))->pluck('branch_id', 'id')->all();
        $scope = $this->context->require()->scope;
        $allowed = $this->scope->branches();

        return array_values(array_filter($list, static function (Substitution $s) use ($entries, $timetables, $scope, $allowed): bool {
            $e = $entries[$s->entry_id] ?? null;
            if ($e === null) {
                return false;
            }

            return match ($scope->kind) {
                AccessScope::ASSIGNMENTS => $s->substitute_teacher_id === $scope->teacherId || $e->teacher_id === $scope->teacherId,
                AccessScope::SELF => $s->substitute_teacher_id === $scope->personId || $e->teacher_id === $scope->personId,
                AccessScope::CHILDREN => false,
                default => $allowed === null || in_array($timetables[$e->timetable_id] ?? null, $allowed, true),
            };
        }));
    }

    public function create(string $entryId, CarbonImmutable $onDate, string $substituteId, ?string $roomId, ?string $reason): Substitution
    {
        return TenantDB::transaction(function () use ($entryId, $onDate, $substituteId, $roomId, $reason): Substitution {
            $entry = TimetableEntry::query()->find($entryId) ?? throw new NotFoundProblem('TimetableEntry', $entryId);
            $t = $this->timetables->timetable($entry->timetable_id);
            if ($t->status !== Lessons::PUBLISHED) {
                throw new DomainProblem('timetable-not-published', 'Substitutions apply to the published timetable');
            }
            if ($this->lessons->inEffect($t->branch_id, $onDate)?->id !== $t->id) {
                throw new DomainProblem('not-in-effect', "This timetable is not in effect on {$onDate->toDateString()}");
            }
            $slot = PeriodSlot::query()->findOrFail($entry->period_slot_id);
            if ($slot->day_of_week !== $onDate->dayOfWeekIso) {
                throw new DomainProblem('wrong-day', "The lesson is not given on {$onDate->toDateString()}");
            }
            if ($substituteId === $entry->teacher_id) {
                throw new DomainProblem('same-teacher', 'The substitute is the regular teacher');
            }
            $sub = $this->people->staff([$substituteId])[$substituteId] ?? throw new NotFoundProblem('Staff', $substituteId);
            if ($sub->branchId !== $t->branch_id) {
                throw new DomainProblem('branch-mismatch', 'The substitute works in another branch');
            }
            if (Substitution::query()->where('entry_id', $entry->id)->where('on_date', $onDate->toDateString())->exists()) {
                throw new ConflictProblem('substitution-exists', "This lesson already has a substitute on {$onDate->toDateString()}");
            }
            $from = Lessons::hhmm($slot->starts_at);
            $to = Lessons::hhmm($slot->ends_at);
            $overlapping = static fn (Lesson $l): bool => $l->startsAt < $to && $from < $l->endsAt;
            /** @var list<Conflict> $clashes */
            $clashes = [];
            if (($l = array_find($this->lessons->ofTeacher($substituteId, $onDate), $overlapping)) !== null) {
                $clashes[] = ['kind' => 'TEACHER', 'severity' => 'ERROR', 'periodSlotId' => $slot->id, 'date' => $onDate->toDateString(), 'resourceId' => $substituteId,
                    'existingEntryId' => $l->entryId, 'message' => ($sub->fullName['ar'] ?? '').' teaches another lesson at that time'];
            }
            if ($roomId !== null) {
                $l = array_find($this->lessons->inTimetable($t, $onDate), static fn (Lesson $l): bool => $l->roomId === $roomId && $l->entryId !== $entry->id && $overlapping($l));
                if ($l !== null) {
                    $clashes[] = ['kind' => 'ROOM', 'severity' => 'ERROR', 'periodSlotId' => $slot->id, 'date' => $onDate->toDateString(), 'resourceId' => $roomId,
                        'existingEntryId' => $l->entryId, 'message' => 'The room is used at that time'];
                }
            }
            if ($clashes !== []) {
                throw new ConflictProblem('schedule-conflict', $clashes[0]['message'], ['conflicts' => $clashes]);
            }
            $trimmed = $reason === null ? null : mb_substr(trim($reason), 0, 500);
            $saved = Substitution::query()->create([
                'entry_id' => $entry->id, 'on_date' => $onDate->toDateString(), 'substitute_teacher_id' => $substituteId, 'room_id' => $roomId, 'reason' => $trimmed,
            ]);
            if ($sub->userId !== null) {
                $subject = $this->academic->subject($entry->subject_id)?->name['ar'] ?? '';
                $class = $entry->class_section_id !== null
                    ? ($this->academic->classInfo($entry->class_section_id)?->name['ar'] ?? null)
                    : ($entry->elective_group_id === null ? null : ($this->curriculum->electiveGroups([$entry->elective_group_id])[$entry->elective_group_id]?->name['ar'] ?? null));
                $this->notifications->notify(new NotificationRequest(
                    [$sub->userId], 'scheduling.substitution-assigned', NotificationCategory::Schedule,
                    ['subject' => $subject, 'class' => $class ?? '', 'date' => $onDate->toDateString(), 'periodNo' => (string) $slot->period_no, 'time' => "{$from}–{$to}"],
                    "substitution:{$saved->id}", "taallam://calendar?date={$onDate->toDateString()}",
                ));
            }

            return $saved;
        });
    }
}
