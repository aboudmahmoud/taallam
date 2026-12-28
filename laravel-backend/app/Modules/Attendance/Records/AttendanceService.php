<?php

declare(strict_types=1);

namespace App\Modules\Attendance\Records;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Attendance\Events\AttendanceRecorded;
use App\Modules\Attendance\Events\StudentAbsent;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Models\AttendanceSession;
use App\Modules\Attendance\Models\Excuse;
use App\Modules\Attendance\Models\StaffAttendance;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Modules\Scheduling\Api\Lesson;
use App\Modules\Scheduling\SchedulingApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Database\ChangeSeq;
use App\Platform\Delayed\DelayedEvents;
use App\Platform\Http\Problems\AccessDeniedProblem;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use DateInterval;
use DateTimeZone;

/**
 * Class attendance (R9.1–R9.3), excuses, summaries, staff attendance (R9.5) and the delayed absence alert (R9.4)
 * (Kotlin `AttendanceService`).
 *
 * @phpstan-type RecordInput array{studentId: string, status: string, minutesLate: int|null, excuseReason: string|null, takenAt: CarbonImmutable|null}
 * @phpstan-type SessionInput array{classSectionId: string, onDate: CarbonImmutable, periodNo: int|null, subjectId: string|null, mode: string, records: list<RecordInput>}
 * @phpstan-type RecordPatch array{status: string|null, minutesLate: int|null, excuseReason: string|null}
 */
final readonly class AttendanceService
{
    public const array MODES = ['DAILY', 'PERIOD'];

    public const array STATUSES = ['PRESENT', 'ABSENT', 'LATE', 'EXCUSED', 'EARLY_LEAVE'];

    public const array DIRECTIONS = ['IN', 'OUT'];

    public function __construct(
        private AcademicApi $academic,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private SchedulingApi $scheduling,
        private TenancyApi $tenancy,
        private DelayedEvents $delayed,
        private OutboxWriter $outbox,
        private ScopeResolver $scope,
        private TenantContext $context,
    ) {}

    // ---- class attendance (R9.1, R9.2)

    /**
     * Records a session (creating it or merging into the existing one for that class, day and period). Per record the
     * newest `takenAt` wins; a record an administrator edited (locked) is kept against teachers' submissions.
     *
     * @param  SessionInput  $d
     */
    public function submit(array $d, string $source = 'MANUAL', ?CarbonImmutable $defaultTakenAt = null): AttendanceSession
    {
        return TenantDB::transaction(function () use ($d, $source, $defaultTakenAt): AttendanceSession {
            $c = $this->classFor($d['classSectionId']);
            if ($d['onDate']->gt($this->today())) {
                throw new DomainProblem('future-date', 'Attendance cannot be taken for a future day');
            }
            if (($d['mode'] === 'PERIOD') !== ($d['periodNo'] !== null)) {
                throw new DomainProblem('period-required', 'Period attendance needs periodNo; daily attendance has none');
            }
            $teacher = $this->requireTakes($c, $d['onDate'], $d['periodNo'], $d['subjectId']);
            $roster = $this->people->rosters([$c->id], $d['onDate'])[$c->id] ?? [];
            $ids = array_column($d['records'], 'studentId');
            $outside = array_values(array_diff($ids, $roster));
            if ($outside !== []) {
                throw new DomainProblem('not-in-class', "Students not enrolled in the class on {$d['onDate']->toDateString()}: ".implode(', ', $outside), ['studentIds' => $outside]);
            }
            if (count(array_unique($ids)) !== count($ids)) {
                throw new DomainProblem('duplicate-student', 'A student appears twice');
            }
            $now = CarbonImmutable::now('UTC');
            $user = $this->context->require()->userId;
            $session = $this->findSession($c->id, $d['onDate'], $d['periodNo']) ?? AttendanceSession::query()->create([
                'branch_id' => $c->branchId, 'class_section_id' => $c->id, 'on_date' => $d['onDate']->toDateString(), 'period_no' => $d['periodNo'],
                'subject_id' => $d['subjectId'], 'mode' => $d['mode'], 'taken_by' => $user, 'teacher_id' => $teacher, 'submitted_at' => $now,
            ]);
            if ($session->mode !== $d['mode']) {
                throw new DomainProblem('mode-mismatch', "This session was taken in {$session->mode} mode");
            }
            $session->submitted_at = $now;
            $session->taken_by = $user ?? $session->taken_by;
            if ($teacher !== null) {
                $session->teacher_id = $teacher;
            }
            if ($d['subjectId'] !== null) {
                $session->subject_id = $d['subjectId'];
            }
            $session->save();

            $admin = $this->isAdministrator();
            $existing = AttendanceRecord::query()->where('session_id', $session->id)->get()->keyBy('student_id')->all();
            foreach ($d['records'] as $r) {
                $takenAt = $r['takenAt'] ?? $defaultTakenAt ?? $now;
                $excuse = $this->excuseOn($r['studentId'], $d['onDate']);
                $status = $r['status'] === 'ABSENT' && $excuse instanceof Excuse ? 'EXCUSED' : $r['status'];
                $current = $existing[$r['studentId']] ?? null;
                if (! $current instanceof AttendanceRecord) {
                    AttendanceRecord::query()->create([
                        'session_id' => $session->id, 'student_id' => $r['studentId'], 'status' => $status, 'minutes_late' => $status === 'LATE' ? $r['minutesLate'] : null,
                        'excuse_reason' => $r['excuseReason'] ?? $excuse?->reason, 'excuse_id' => $status === 'EXCUSED' ? $excuse?->id : null, 'source' => $source,
                        'taken_at' => $takenAt, 'locked' => $admin,
                    ]);
                } elseif (($admin || ! $current->locked) && ! $takenAt->lt($current->taken_at)) {
                    $current->status = $status;
                    $current->minutes_late = $status === 'LATE' ? $r['minutesLate'] : null;
                    $current->excuse_reason = $r['excuseReason'] ?? $excuse->reason ?? ($status === 'EXCUSED' ? $current->excuse_reason : null);
                    $current->excuse_id = $status === 'EXCUSED' ? $excuse?->id : null;
                    $current->source = $source;
                    $current->taken_at = $takenAt;
                    if ($admin) {
                        $current->locked = true;
                    }
                    $current->isDirty() ? $current->save() : $current->touch();
                }
            }
            $this->touch($session->id);
            foreach ($d['records'] as $r) {
                $this->refreshAbsenceAlert($r['studentId'], $d['onDate']);
            }

            return $session;
        });
    }

    /** @param RecordPatch $patch */
    public function update(string $recordId, array $patch, ?int $expected, ?CarbonImmutable $takenAt = null): AttendanceRecord
    {
        return TenantDB::transaction(function () use ($recordId, $patch, $expected, $takenAt): AttendanceRecord {
            $r = AttendanceRecord::query()->find($recordId) ?? throw new NotFoundProblem('AttendanceRecord', $recordId);
            $s = AttendanceSession::query()->findOrFail($r->session_id);
            $c = $this->classFor($s->class_section_id);
            $this->requireTakes($c, $s->on_date, $s->period_no, $s->subject_id);
            Versioning::checkModel($r, $expected);
            $admin = $this->isAdministrator();
            if ($r->locked && ! $admin) {
                throw new ConflictProblem('record-locked', 'An administrator corrected this record');
            }
            $at = $takenAt ?? CarbonImmutable::now('UTC');
            if ($patch['status'] !== null) {
                $r->status = $patch['status'];
            }
            if ($patch['minutesLate'] !== null || $patch['status'] !== null) {
                $r->minutes_late = $r->status === 'LATE' ? $patch['minutesLate'] : null;
            }
            if ($patch['excuseReason'] !== null) {
                $r->excuse_reason = mb_substr(trim($patch['excuseReason']), 0, 1000);
            }
            $r->taken_at = $r->taken_at->gt($at) ? $r->taken_at : $at;
            if ($admin) {
                $r->locked = true;
            }
            $r->isDirty() ? $r->save() : $r->touch();
            $this->touch($s->id);
            $this->refreshAbsenceAlert($r->student_id, $s->on_date);

            return $r;
        });
    }

    public function record(string $id): AttendanceRecord
    {
        return AttendanceRecord::query()->find($id) ?? throw new NotFoundProblem('AttendanceRecord', $id);
    }

    /**
     * Sessions with their records; parents and students see only their own rows.
     *
     * @return list<array{session: AttendanceSession, records: list<AttendanceRecord>}>
     */
    public function list(?string $classId, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $end = $to ?? $this->today();
        $start = $from ?? $end->subDays(6);
        if ($end->lt($start) || $start->addDays(93)->lt($end)) {
            throw new DomainProblem('invalid-range', 'Give a range of at most 93 days');
        }
        $scope = $this->context->require()->scope;
        $q = AttendanceSession::query()->whereBetween('on_date', [$start->toDateString(), $end->toDateString()])->oldest('on_date')->orderBy('period_no')->orderBy('id');
        if ($classId !== null) {
            $c = $this->academic->classInfo($classId) ?? throw new NotFoundProblem('ClassSection', $classId);
            $this->scope->requireBranch($c->branchId);
            if ($scope->kind === AccessScope::ASSIGNMENTS && ! in_array($classId, $this->teacherClasses((string) $scope->teacherId, $end), true)) {
                throw new NotFoundProblem('ClassSection', $classId);
            }
            $list = $q->where('class_section_id', $classId)->get()->all();
        } elseif ($scope->kind === AccessScope::ASSIGNMENTS) {
            $list = $q->whereIn('class_section_id', $this->teacherClasses((string) $scope->teacherId, $end))->get()->all();
        } else {
            $allowed = $this->scope->branches();
            $list = array_values(array_filter($q->get()->all(), static fn (AttendanceSession $s): bool => $allowed === null || in_array($s->branch_id, $allowed, true)));
        }
        $visible = match ($scope->kind) {
            AccessScope::CHILDREN => $scope->studentIds,
            AccessScope::SELF => $scope->personId === null ? [] : [$scope->personId],
            AccessScope::NONE => [],
            default => null,
        };
        $bySession = [];
        if ($list !== []) {
            foreach (AttendanceRecord::query()->whereIn('session_id', array_map(static fn (AttendanceSession $s): string => $s->id, $list))->orderBy('id')->get() as $r) {
                $bySession[$r->session_id][] = $r;
            }
        }
        $out = [];
        foreach ($list as $s) {
            $rows = array_values(array_filter($bySession[$s->id] ?? [], static fn (AttendanceRecord $r): bool => $visible === null || in_array($r->student_id, $visible, true)));
            if ($visible !== null && $rows === []) {
                continue;
            }
            $out[] = ['session' => $s, 'records' => $rows];
        }

        return $out;
    }

    /** @return list<AttendanceRecord> */
    public function recordsOf(string $sessionId): array
    {
        return array_values(AttendanceRecord::query()->where('session_id', $sessionId)->orderBy('id')->get()->all());
    }

    // ---- QR at the gate or in class (R9.3)

    public function scan(string $qrPayload, CarbonImmutable $scannedAt, ?string $direction): AttendanceRecord
    {
        return TenantDB::transaction(function () use ($qrPayload, $scannedAt, $direction): AttendanceRecord {
            $now = CarbonImmutable::now('UTC');
            if ($scannedAt->gt($now->addSeconds(300))) {
                throw new DomainProblem('future-scan', 'The scan time is in the future');
            }
            $student = $this->people->verifyStudentCard($qrPayload);
            $classId = $student->classId ?? throw new DomainProblem('no-class', 'The student is not enrolled in a class');
            $c = $this->classFor($classId);
            $local = $scannedAt->setTimezone($this->zone());
            $day = CarbonImmutable::parse($local->toDateString(), 'UTC');
            $bounds = $this->scheduling->schoolDay($c->branchId, $day);
            $session = $this->findSession($c->id, $day, null) ?? AttendanceSession::query()->create([
                'branch_id' => $c->branchId, 'class_section_id' => $c->id, 'on_date' => $day->toDateString(), 'period_no' => null, 'subject_id' => null,
                'mode' => 'DAILY', 'taken_by' => $this->context->require()->userId, 'teacher_id' => null, 'submitted_at' => $now,
            ]);
            $record = AttendanceRecord::query()->where('session_id', $session->id)->where('student_id', $student->id)->first();
            $time = self::minutes($local->format('H:i:s'));
            if (($direction ?? 'IN') === 'IN') {
                $late = $bounds === null ? null : (int) floor($time - self::minutes($bounds->startsAt) - (int) config('taallam.attendance.late_grace_minutes', 10));
                $late = $late !== null && $late > 0 ? $late : null;
                $status = $late !== null ? 'LATE' : 'PRESENT';
                if (! $record instanceof AttendanceRecord) {
                    $record = AttendanceRecord::query()->create([
                        'session_id' => $session->id, 'student_id' => $student->id, 'status' => $status, 'minutes_late' => $late, 'source' => 'QR', 'taken_at' => $scannedAt,
                    ]);
                } elseif ($record->status === 'ABSENT' && ! $record->locked) {
                    // First arrival counts; a student marked absent who then arrives is late, unless an administrator decided otherwise.
                    $record->fill(['status' => 'LATE', 'minutes_late' => $late ?? 0, 'source' => 'QR', 'taken_at' => $scannedAt])->save();
                }
            } else {
                $early = $bounds !== null && $time < self::minutes($bounds->endsAt);
                if (! $record instanceof AttendanceRecord) {
                    $record = AttendanceRecord::query()->create([
                        'session_id' => $session->id, 'student_id' => $student->id, 'status' => $early ? 'EARLY_LEAVE' : 'PRESENT', 'source' => 'QR', 'taken_at' => $scannedAt,
                    ]);
                } elseif ($early && ! $record->locked && in_array($record->status, ['PRESENT', 'LATE'], true)) {
                    $record->fill(['status' => 'EARLY_LEAVE', 'source' => 'QR', 'taken_at' => $scannedAt])->save();
                }
            }
            $this->touch($session->id);
            $this->refreshAbsenceAlert($student->id, $day);

            return $record;
        });
    }

    // ---- excuses (R9.2)

    public function submitExcuse(string $studentId, CarbonImmutable $from, CarbonImmutable $to, string $reason, ?string $documentFileId): void
    {
        $this->requireStudentAccess($studentId);
        if ($to->lt($from)) {
            throw new DomainProblem('invalid-range', 'The excuse ends before it starts');
        }
        if ($from->addDays(30)->lt($to)) {
            throw new DomainProblem('invalid-range', 'An excuse covers at most 31 days');
        }
        if (trim($reason) === '') {
            throw new DomainProblem('reason-required', 'Give the reason');
        }
        TenantDB::transaction(function () use ($studentId, $from, $to, $reason, $documentFileId): void {
            $excuse = Excuse::query()->create([
                'student_id' => $studentId, 'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(), 'reason' => mb_substr(trim($reason), 0, 1000),
                'document_file_id' => $documentFileId, 'submitted_by' => $this->context->require()->userId,
            ]);
            $affected = array_values(array_filter($this->recordsOfStudent($studentId, $from, $to), static fn (AttendanceRecord $r): bool => $r->status === 'ABSENT' && ! $r->locked));
            $sessionIds = array_values(array_unique(array_map(static fn (AttendanceRecord $r): string => $r->session_id, $affected)));
            $days = $sessionIds === [] ? [] : AttendanceSession::query()->whereIn('id', $sessionIds)->get()->map(static fn (AttendanceSession $s): string => $s->on_date->toDateString())->unique()->values()->all();
            foreach ($affected as $r) {
                $r->fill(['status' => 'EXCUSED', 'excuse_reason' => $excuse->reason, 'excuse_id' => $excuse->id])->save();
            }
            foreach ($sessionIds as $id) {
                $this->touch($id);
            }
            for ($day = $from; ! $day->gt($to); $day = $day->addDay()) {
                $this->refreshAbsenceAlert($studentId, $day);
            }
            foreach ($days as $day) {
                $this->refreshAbsenceAlert($studentId, CarbonImmutable::parse($day, 'UTC'));
            }
        });
    }

    // ---- summary

    /** @return list<array{studentId: string, present: int, absent: int, late: int, excused: int, attendanceRate: float|null}> */
    public function summary(?string $studentId, ?string $classId, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $end = $to ?? $this->today();
        $start = $from ?? $end->subDays(29);
        if ($end->lt($start) || $start->addDays(400)->lt($end)) {
            throw new DomainProblem('invalid-range', 'Give a range of at most 400 days');
        }
        $caller = $this->context->require()->scope;
        if ($studentId !== null) {
            $this->requireStudentAccess($studentId);
            $students = [$studentId];
        } elseif ($classId === null && $caller->kind === AccessScope::CHILDREN) {
            $students = $caller->studentIds;
        } elseif ($classId === null && $caller->kind === AccessScope::SELF && $caller->personId !== null) {
            $students = [$caller->personId];
        } elseif ($classId !== null) {
            $c = $this->classFor($classId);
            $scope = $this->context->require()->scope;
            if (in_array($scope->kind, [AccessScope::CHILDREN, AccessScope::SELF], true)) {
                throw new NotFoundProblem('ClassSection', $classId);
            }
            if ($scope->kind === AccessScope::ASSIGNMENTS && ! in_array($c->id, $this->teacherClasses((string) $scope->teacherId, $end), true)) {
                throw new NotFoundProblem('ClassSection', $classId);
            }
            $students = $this->people->rosters([$c->id], $end)[$c->id] ?? [];
        } else {
            throw new DomainProblem('owner-required', 'Give studentId or classId');
        }
        $byStudent = [];
        foreach ($this->recordsOfStudents($students, $start, $end) as $r) {
            $byStudent[$r->student_id][] = $r->status;
        }

        return array_map(static function (string $id) use ($byStudent): array {
            $counts = array_count_values($byStudent[$id] ?? []);
            $present = ($counts['PRESENT'] ?? 0) + ($counts['EARLY_LEAVE'] ?? 0);
            $absent = $counts['ABSENT'] ?? 0;
            $late = $counts['LATE'] ?? 0;
            $counted = $present + $late + $absent;

            return [
                'studentId' => $id, 'present' => $present, 'absent' => $absent, 'late' => $late, 'excused' => $counts['EXCUSED'] ?? 0,
                // BigDecimal at 4 places, half-up.
                'attendanceRate' => $counted === 0 ? null : round(($present + $late) / $counted, 4, PHP_ROUND_HALF_UP),
            ];
        }, $students);
    }

    // ---- staff attendance (R9.5)

    public function staffCheck(?string $staffId, string $direction, ?CarbonImmutable $at, ?string $qrPayload, string $source = 'MANUAL'): StaffAttendance
    {
        if ($qrPayload !== null) {
            throw new DomainProblem('staff-badge-unsupported', 'Staff badges are not issued yet; check in by staff record');
        }
        $ctx = $this->context->require();
        $self = $ctx->userId === null ? null : $this->people->staffByUser($ctx->userId);
        if ($staffId === null || $staffId === $self?->id) {
            $target = $self ?? throw new DomainProblem('not-staff', 'Your account has no staff record');
        } elseif (in_array($ctx->scope->kind, [AccessScope::ASSIGNMENTS, AccessScope::SELF, AccessScope::CHILDREN], true)) {
            throw new AccessDeniedProblem('attendance:staff:check (others)');
        } else {
            $target = $this->people->staff([$staffId])[$staffId] ?? throw new NotFoundProblem('Staff', $staffId);
        }
        $this->scope->requireBranch($target->branchId);
        $now = CarbonImmutable::now('UTC');
        $time = $at ?? $now;
        if ($time->gt($now->addSeconds(300))) {
            throw new DomainProblem('future-scan', 'The time is in the future');
        }

        return TenantDB::transaction(function () use ($target, $direction, $time, $source): StaffAttendance {
            $local = $time->setTimezone($this->zone());
            $day = CarbonImmutable::parse($local->toDateString(), 'UTC');
            $row = StaffAttendance::query()->where('staff_id', $target->id)->where('on_date', $day->toDateString())->lockForUpdate()->first()
                ?? StaffAttendance::query()->create(['staff_id' => $target->id, 'branch_id' => $target->branchId, 'on_date' => $day->toDateString(), 'source' => $source, 'status' => 'PRESENT']);
            if ($direction === 'IN') {
                if (! $row->check_in instanceof CarbonImmutable || $time->lt($row->check_in)) {
                    $row->check_in = $time;
                    $start = $this->scheduling->schoolDay($target->branchId, $day)?->startsAt;
                    $row->status = $start !== null && self::minutes($local->format('H:i:s')) > self::minutes($start) + (int) config('taallam.attendance.late_grace_minutes', 10) ? 'LATE' : 'PRESENT';
                    $row->source = $source;
                }
            } elseif (! $row->check_out instanceof CarbonImmutable || $time->gt($row->check_out)) {
                $row->check_out = $time;
            }
            $row->save();

            return $row;
        });
    }

    /** @return list<StaffAttendance> */
    public function staffList(?CarbonImmutable $from, ?CarbonImmutable $to, ?string $branchId): array
    {
        $end = $to ?? $this->today();
        $start = $from ?? $end;
        if ($end->lt($start) || $start->addDays(93)->lt($end)) {
            throw new DomainProblem('invalid-range', 'Give a range of at most 93 days');
        }
        $ctx = $this->context->require();
        $own = null;
        if (in_array($ctx->scope->kind, [AccessScope::ASSIGNMENTS, AccessScope::SELF], true)) {
            $own = ($ctx->userId === null ? null : $this->people->staffByUser($ctx->userId))?->id;
            if ($own === null) {
                return [];
            }
        } elseif (in_array($ctx->scope->kind, [AccessScope::CHILDREN, AccessScope::NONE], true)) {
            return [];
        }
        $allowed = $this->scope->branches();

        return array_values(array_filter(
            StaffAttendance::query()->whereBetween('on_date', [$start->toDateString(), $end->toDateString()])->oldest('on_date')->orderBy('id')->get()->all(),
            static fn (StaffAttendance $a): bool => ($own === null || $a->staff_id === $own) && ($branchId === null || $a->branch_id === $branchId)
                && ($allowed === null || in_array($a->branch_id, $allowed, true)),
        ));
    }

    // ---- absence alerts (R9.4)

    /** Whether the student is still recorded absent on `$day` (used again when the delayed alert is released). */
    public function isAbsent(string $studentId, CarbonImmutable $day): bool
    {
        return array_any($this->recordsOfStudent($studentId, $day, $day), static fn (AttendanceRecord $r): bool => $r->status === 'ABSENT');
    }

    public function zone(): string
    {
        $tenant = $this->context->tenantIdOrNull();
        $zone = $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->timeZone;

        return $zone !== null && in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'Africa/Cairo';
    }

    /** The school's date today, at midnight UTC like every LocalDate here. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }

    /**
     * One alert per student and day, sent after the correction delay unless every absence of the day was corrected in
     * the meantime. Re-marking within the window does not postpone it.
     */
    private function refreshAbsenceAlert(string $studentId, CarbonImmutable $day): void
    {
        $tenant = $this->context->tenantId();
        $key = "absence:{$studentId}:{$day->toDateString()}";
        if ($this->isAbsent($studentId, $day)) {
            if (! $this->delayed->isPending($tenant, $key)) {
                $delay = new DateInterval((string) config('taallam.attendance.absence_notify_delay', 'PT3M'));
                $this->delayed->schedule($key, new StudentAbsent($tenant, $studentId, $day), Instant::now()->add($delay));
            }
        } else {
            $this->delayed->cancel($tenant, $key);
        }
    }

    // ---- helpers

    private function findSession(string $classId, CarbonImmutable $day, ?int $periodNo): ?AttendanceSession
    {
        $q = AttendanceSession::query()->where('class_section_id', $classId)->where('on_date', $day->toDateString());
        $periodNo === null ? $q->whereNull('period_no') : $q->where('period_no', $periodNo);

        return $q->first();
    }

    private function excuseOn(string $studentId, CarbonImmutable $day): ?Excuse
    {
        return Excuse::query()->where('student_id', $studentId)->where('to_date', '>=', $day->toDateString())->where('from_date', '<=', $day->toDateString())
            ->orderBy('id')->first();
    }

    /** @return list<AttendanceRecord> */
    private function recordsOfStudent(string $studentId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->recordsOfStudents([$studentId], $from, $to);
    }

    /**
     * @param  list<string>  $studentIds
     * @return list<AttendanceRecord>
     */
    private function recordsOfStudents(array $studentIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($studentIds === []) {
            return [];
        }

        return array_values(AttendanceRecord::query()->whereIn('student_id', $studentIds)
            ->whereIn('session_id', static fn ($q) => $q->select('id')->from('attendance_session')->whereNull('deleted_at')->whereBetween('on_date', [$from->toDateString(), $to->toDateString()]))
            ->orderBy('id')->get()->all());
    }

    private function classFor(string $id): ClassInfo
    {
        $c = $this->academic->classInfo($id) ?? throw new NotFoundProblem('ClassSection', $id);
        $this->scope->requireBranch($c->branchId);

        return $c;
    }

    /**
     * Who may take attendance for a class: administrators of its branch; a teacher who is its homeroom teacher, teaches
     * it that day, or (per period) gives that period's lesson, including as a substitute. Returns the teacher's staff id.
     */
    private function requireTakes(ClassInfo $c, CarbonImmutable $day, ?int $periodNo, ?string $subjectId): ?string
    {
        $scope = $this->context->require()->scope;
        if ($scope->kind !== AccessScope::ASSIGNMENTS) {
            if (in_array($scope->kind, [AccessScope::CHILDREN, AccessScope::SELF, AccessScope::NONE], true)) {
                throw new AccessDeniedProblem('attendance:record:create');
            }

            return null;
        }
        $teacher = (string) $scope->teacherId;
        $days = (int) config('taallam.attendance.teacher_backfill_days', 7);
        if ($day->lt($this->today()->subDays($days))) {
            throw new DomainProblem('too-old', "Teachers can record attendance for the last {$days} days");
        }
        $lessons = $this->scheduling->lessonsOfClass($c->id, $day);
        $allowed = $periodNo !== null && $lessons !== []
            ? array_any($lessons, static fn (Lesson $l): bool => $l->periodNo === $periodNo && $l->teacherId === $teacher)
            : $c->homeroomTeacherId === $teacher || array_any($lessons, static fn (Lesson $l): bool => $l->teacherId === $teacher)
                || array_any($this->curriculum->activeAssignments($day, $teacher), static fn (AssignmentInfo $a): bool => $a->classSectionId === $c->id && ($subjectId === null || $a->subjectId === $subjectId));
        if (! $allowed) {
            throw new NotFoundProblem('ClassSection', $c->id);
        }

        return $teacher;
    }

    /** @return list<string> */
    private function teacherClasses(string $teacherId, CarbonImmutable $day): array
    {
        $assigned = array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId, $this->curriculum->activeAssignments($day, $teacherId)));

        return array_values(array_unique([...$assigned, ...$this->academic->homeroomClasses($teacherId)]));
    }

    private function requireStudentAccess(string $studentId): void
    {
        $scope = $this->context->require()->scope;
        $allowed = match ($scope->kind) {
            AccessScope::CHILDREN => in_array($studentId, $scope->studentIds, true),
            AccessScope::SELF => $studentId === $scope->personId,
            AccessScope::ASSIGNMENTS => ($class = $this->people->currentClasses([$studentId])[$studentId] ?? null) !== null
                && in_array($class, $this->teacherClasses((string) $scope->teacherId, $this->today()), true),
            AccessScope::NONE => false,
            default => ($branch = $this->people->studentBranches([$studentId])[$studentId] ?? null) !== null
                && (($allowed = $this->scope->branches()) === null || in_array($branch, $allowed, true)),
        };
        if (! $allowed) {
            throw new NotFoundProblem('Student', $studentId);
        }
    }

    /** Administrators are roles not limited to their own classes or children. */
    private function isAdministrator(): bool
    {
        return in_array($this->context->require()->scope->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT], true);
    }

    /** Marks the session changed (devices resync it) and publishes it as it now stands (for analytics, ADR-0020). */
    private function touch(string $sessionId): void
    {
        ChangeSeq::touch(TenantDB::table('attendance_session')->where('id', $sessionId), ['updated_at' => Instant::toDb(Instant::now())]);
        $s = AttendanceSession::query()->find($sessionId);
        if ($s === null) {
            return;
        }
        $rows = array_map(static fn (AttendanceRecord $r): array => ['studentId' => $r->student_id, 'status' => $r->status, 'minutesLate' => $r->minutes_late], $this->recordsOf($sessionId));
        $this->outbox->record(new AttendanceRecorded($this->context->tenantId(), $s->id, $s->branch_id, $s->class_section_id, $s->on_date, $s->period_no, $s->subject_id, $s->teacher_id, $rows));
    }

    private static function minutes(string $time): float
    {
        $p = array_map(intval(...), explode(':', $time));

        return $p[0] * 60 + ($p[1] ?? 0) + ($p[2] ?? 0) / 60;
    }
}
