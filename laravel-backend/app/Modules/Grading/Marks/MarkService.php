<?php

declare(strict_types=1);

namespace App\Modules\Grading\Marks;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Grading\Calc\CategoryKey;
use App\Modules\Grading\Events\GradeAmended;
use App\Modules\Grading\Events\GradesPublished;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\Mark;
use App\Modules\Grading\Models\MarkAmendment;
use App\Modules\Grading\Results\ResultService;
use App\Modules\Grading\Support\GradingAccess;
use App\Modules\Grading\Support\Num;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Database\SessionFlags;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Grade entry (M15, Kotlin `MarkService`): assessments per teaching assignment, the mark grid with per-row optimistic
 * versions, the batch workflow DRAFT → SUBMITTED → APPROVED → PUBLISHED with four-eyes review, and amendments of
 * published marks, which are the only way a published mark changes (enforced by a database trigger, AT-7.4).
 *
 * @phpstan-type AssessmentInput array{teachingAssignmentId: string, categoryKey: string, gradingPeriodId: string, title: array{ar: string, en: string|null}, heldOn: CarbonImmutable|null, maxMarks: BigDecimal, examId: string|null, sittingId: string|null}
 * @phpstan-type MarkWrite array{studentId: string, value: BigDecimal|null, special: string|null, comment: string|null, baseVersion: int|null}
 * @phpstan-type AmendRequest array{newValue: BigDecimal|null, special: string|null, reason: string}
 */
final readonly class MarkService
{
    public const array STATUSES = ['DRAFT', 'SUBMITTED', 'APPROVED', 'RETURNED', 'PUBLISHED'];

    public const array ACTIONS = ['SUBMIT', 'APPROVE', 'RETURN', 'PUBLISH'];

    public const array SPECIALS = ['ABS', 'EXC', 'CHEAT'];

    public function __construct(
        private ResultService $results,
        private GradingAccess $access,
        private CurriculumApi $curriculum,
        private AcademicApi $academic,
        private PeopleApi $people,
        private AuditTrail $audit,
        private OutboxWriter $outbox,
        private SessionFlags $flags,
        private TenantContext $context,
    ) {}

    // ─────────────── assessments ───────────────

    /**
     * @param  AssessmentInput  $w
     * @return array<string, mixed>
     */
    public function create(array $w): array
    {
        return TenantDB::transaction(function () use ($w): array {
            $ta = $this->curriculum->assignment($w['teachingAssignmentId']) ?? throw new NotFoundProblem('TeachingAssignment', $w['teachingAssignmentId']);
            $class = $ta->classSectionId === null ? null : $this->academic->classInfo($ta->classSectionId);
            $branch = $class->branchId ?? $this->academic->year($ta->academicYearId)->branchId ?? throw new NotFoundProblem('AcademicYear', $ta->academicYearId);
            $mine = $this->access->staffId() === $ta->teacherId;
            if (! $mine && ($this->access->isTeacher() || ! $this->access->officeSees($branch, $ta->subjectId))) {
                throw new NotFoundProblem('TeachingAssignment', $w['teachingAssignmentId']);
            }
            $period = $this->academic->gradingPeriod($w['gradingPeriodId']);
            if ($period === null || $period->academicYearId !== $ta->academicYearId) {
                throw new DomainProblem('period-not-in-year', "The grading period is not in the assignment's year");
            }
            if (! $w['maxMarks']->isPositive() || $w['maxMarks']->isGreaterThan(1000)) {
                throw new DomainProblem('invalid-max-marks', 'Maximum marks are between 0 and 1000');
            }
            if (trim($w['title']['ar']) === '' && trim($w['title']['en'] ?? '') === '') {
                throw new DomainProblem('title-required', 'Give the assessment a title');
            }
            if ($w['heldOn'] !== null && ($w['heldOn']->lt($period->startsOn) || $w['heldOn']->gt($period->endsOn))) {
                throw new DomainProblem('date-outside-period', 'The date is outside the grading period');
            }
            $a = new GradedAssessment([
                'teaching_assignment_id' => $ta->id, 'academic_year_id' => $ta->academicYearId, 'branch_id' => $branch, 'subject_id' => $ta->subjectId,
                'class_section_id' => $ta->classSectionId, 'elective_group_id' => $ta->electiveGroupId, 'grade_node_id' => $class?->gradeNodeId,
                'category_key' => $w['categoryKey'], 'grading_period_id' => $period->id, 'title' => Binding::store($w['title']), 'held_on' => $w['heldOn'],
                'max_marks' => (string) $w['maxMarks']->toScale(2, RoundingMode::HalfUp), 'exam_id' => $w['examId'], 'sitting_id' => $w['sittingId'],
                'source' => $w['sittingId'] !== null ? 'ONLINE' : 'MANUAL', 'batch_status' => 'DRAFT',
            ]);
            $a->save();
            $this->audit->record('grading.assessment.create', 'Assessment', $a->id, after: ['title' => $a->title['ar'] ?? '', 'maxMarks' => (float) $a->max_marks, 'category' => $a->category_key]);

            return self::dto($a);
        });
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $teachingAssignmentId, ?string $gradingPeriodId, ?string $status): array
    {
        return TenantDB::transaction(fn (): array => array_values($this->access->onlyVisible(GradedAssessment::query())
            ->when($teachingAssignmentId !== null, static fn ($q) => $q->where('teaching_assignment_id', $teachingAssignmentId))
            ->when($gradingPeriodId !== null, static fn ($q) => $q->where('grading_period_id', $gradingPeriodId))
            ->when($status !== null, static fn ($q) => $q->where('batch_status', $status))
            ->orderByRaw('held_on is null, held_on desc')->latest('created_at')->limit(500)->get()->map(self::dto(...))->all()));
    }

    /**
     * Assessments created for an online sitting (the assessment module's sittings).
     *
     * @return list<GradedAssessment>
     */
    public function ofSitting(string $sittingId): array
    {
        return array_values(GradedAssessment::query()->where('sitting_id', $sittingId)->get()->all());
    }

    // ─────────────── mark sheet ───────────────

    /** @return array<string, mixed> */
    public function sheet(string $id): array
    {
        return TenantDB::transaction(fn (): array => $this->sheetOf($this->load($id)));
    }

    /**
     * @param  list<MarkWrite>  $rows
     * @return array<string, mixed>
     */
    public function save(string $id, array $rows, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($id, $rows, $expected): array {
            $a = $this->load($id, lock: true);
            if (! self::editable($a)) {
                throw new ConflictProblem('batch-locked', 'These marks are '.strtolower($a->batch_status).' and cannot be edited');
            }
            if (! $this->canEnter($a)) {
                throw new NotFoundProblem('Assessment', $id);
            }
            Versioning::checkModel($a, $expected);
            if (count($rows) > 500) {
                throw new DomainProblem('too-many-rows', 'At most 500 rows');
            }
            $roster = array_flip($this->roster($a));
            $existing = [];
            foreach (Mark::query()->where('assessment_id', $a->id)->lockForUpdate()->get() as $m) {
                $existing[$m->student_id] = $m;
            }
            $max = BigDecimal::of($a->max_marks);
            $errors = [];
            foreach ($rows as $r) {
                $problem = match (true) {
                    ! isset($roster[$r['studentId']]) && ! isset($existing[$r['studentId']]) => 'student-not-in-class',
                    $r['value'] !== null && $r['special'] !== null => 'value-and-special',
                    $r['value'] !== null && ($r['value']->isNegative() || $r['value']->isGreaterThan($max)) => 'out-of-range',
                    $r['value'] !== null && Num::places($r['value']) > 2 => 'too-many-decimals',
                    mb_strlen($r['comment'] ?? '') > 500 => 'comment-too-long',
                    default => null,
                };
                if ($problem !== null) {
                    $errors[] = ['studentId' => $r['studentId'], 'code' => $problem, 'max' => (float) $a->max_marks];
                }
            }
            if ($errors !== []) {
                throw new DomainProblem('invalid-marks', 'Some marks are not valid', ['errors' => $errors]);
            }
            foreach ($rows as $r) {
                $m = $existing[$r['studentId']] ?? null;
                if ($m !== null && $r['baseVersion'] !== null && $r['baseVersion'] !== $m->version) {
                    throw new ConflictProblem('mark-conflict', 'Someone else changed this mark', ['studentId' => $r['studentId'], 'markId' => $m->id, 'version' => $m->version]);
                }
                $comment = $r['comment'] === null || trim($r['comment']) === '' ? null : trim($r['comment']);
                $value = $r['value']?->toScale(2, RoundingMode::HalfUp);
                if ($m !== null && self::same($m->value, $value) && $m->special === $r['special'] && $m->comment === $comment) {
                    continue;
                }
                $target = $m ?? new Mark(['assessment_id' => $a->id, 'student_id' => $r['studentId'], 'source' => 'MANUAL']);
                $target->value = $value === null ? null : (string) $value;
                $target->special = $r['special'];
                $target->comment = $comment;
                if ($m !== null && $m->source === 'ONLINE') {
                    $target->source = 'MANUAL';
                }
                $target->save();
            }
            // The sheet's version moves with every save, so the grid's If-Match sees other editors (OPTIMISTIC_FORCE_INCREMENT).
            $a->version++;
            $a->save();
            $this->audit->record('grading.marks.save', 'Assessment', $a->id, after: ['rows' => count($rows)]);

            return $this->sheetOf($a);
        });
    }

    // ─────────────── workflow (R15.2) ───────────────

    /** @return array<string, mixed> */
    public function transition(string $id, string $action, ?string $comment, ?CarbonImmutable $releaseOn): array
    {
        return TenantDB::transaction(function () use ($id, $action, $comment, $releaseOn): array {
            $a = $this->load($id, lock: true);
            $me = $this->access->userId();
            $from = $a->batch_status;
            $note = $comment === null || trim($comment) === '' ? null : trim($comment);
            switch ($action) {
                case 'SUBMIT':
                    if (! self::editable($a)) {
                        throw new ConflictProblem('invalid-transition', 'Only draft or returned marks can be submitted');
                    }
                    if (! $this->canEnter($a)) {
                        throw new NotFoundProblem('Assessment', $id);
                    }
                    $marked = Mark::query()->where('assessment_id', $a->id)->where(static fn ($q) => $q->whereNotNull('value')->orWhereNotNull('special'))->pluck('student_id')->all();
                    $missing = array_diff($this->roster($a), array_map(strval(...), $marked));
                    if ($missing !== []) {
                        throw new DomainProblem('marks-incomplete', 'Enter a mark or ABS/EXC for every student', ['missing' => count($missing)]);
                    }
                    $a->batch_status = 'SUBMITTED';
                    $a->submitted_by = $me;
                    $a->submitted_at = $this->access->now();
                    break;
                case 'APPROVE':
                case 'RETURN':
                    if (! $this->access->isReviewer()) {
                        throw new DomainProblem('reviewer-only', 'A supervisor reviews submitted marks');
                    }
                    $allowed = $action === 'APPROVE' ? ['SUBMITTED'] : ['SUBMITTED', 'APPROVED'];
                    if (! in_array($from, $allowed, true)) {
                        throw new ConflictProblem('invalid-transition', 'The marks are '.strtolower($from));
                    }
                    if ($a->submitted_by === $me && ! $this->access->reviewsOwnMarks()) {
                        throw new DomainProblem('four-eyes', 'Marks are reviewed by someone other than who submitted them');
                    }
                    if ($action === 'RETURN') {
                        if ($note === null) {
                            throw new DomainProblem('comment-required', 'Say what needs to change');
                        }
                        $a->batch_status = 'RETURNED';
                        $a->review_note = $note;
                    } else {
                        $a->batch_status = 'APPROVED';
                        $a->approved_by = $me;
                        $a->approved_at = $this->access->now();
                        $a->review_note = $note;
                    }
                    break;
                default: // PUBLISH
                    if (! $this->access->isPublisher()) {
                        throw new DomainProblem('publisher-only', 'School administration publishes marks');
                    }
                    if ($from !== 'APPROVED') {
                        throw new ConflictProblem('invalid-transition', 'Only approved marks can be published');
                    }
                    if ($a->submitted_by === $me && ! $this->access->reviewsOwnMarks()) {
                        throw new DomainProblem('four-eyes', 'Marks are published by someone other than who submitted them');
                    }
                    $a->batch_status = 'PUBLISHED';
                    $a->published_by = $me;
                    $a->published_at = $this->access->now();
                    $a->release_on = $releaseOn ?? $this->access->today();
                    TenantDB::table('grading_mark')->where('assessment_id', $a->id)->whereNull('deleted_at')
                        ->update(['published' => true, 'updated_at' => Instant::toDb($this->access->now()), 'updated_by' => $me]);
            }
            $a->save();
            TenantDB::insert('grading_batch_event', [
                'id' => (string) Str::uuid7(), 'assessment_id' => $a->id, 'action' => $action, 'from_status' => $from, 'to_status' => $a->batch_status, 'actor_id' => $me,
                'comment' => $note, 'at' => Instant::toDb($this->access->now()),
            ]);
            $this->audit->record('grading.batch.'.strtolower($action), 'Assessment', $a->id, before: ['status' => $from], after: ['status' => $a->batch_status, 'comment' => $comment]);
            if ($a->batch_status === 'PUBLISHED') {
                $this->results->recomputeFor($a);
                $published = [];
                foreach (TenantDB::table('grading_mark')->where('assessment_id', $a->id)->whereNull('deleted_at')->orderBy('student_id')->get(['student_id', 'value', 'special']) as $r) {
                    $published[] = ['studentId' => (string) $r->student_id, 'value' => $r->value === null ? null : (float) $r->value, 'special' => $r->special === null ? null : (string) $r->special];
                }
                $this->outbox->record(new GradesPublished(
                    $this->context->tenantId(), $a->id, $a->subject_id, (string) ($a->class_section_id ?? $a->elective_group_id), $a->grading_period_id,
                    ($a->release_on ?? $this->access->today())->toDateString(), $a->teaching_assignment_id, $a->branch_id, $a->academic_year_id, $a->class_section_id,
                    $a->elective_group_id, $a->category_key, $a->held_on?->toDateString(), (float) $a->max_marks, $a->exam_id,
                    $a->submitted_at === null ? null : Instant::toJson($a->submitted_at), $a->published_at === null ? null : Instant::toJson($a->published_at), $published,
                ));
            }

            return $this->sheetOf($a->refresh());
        });
    }

    /** @return list<array<string, mixed>> */
    public function events(string $id): array
    {
        return TenantDB::transaction(function () use ($id): array {
            $this->load($id);

            return array_values(TenantDB::table('grading_batch_event')->where('assessment_id', $id)->orderBy('at')->get()->map(static fn (object $r): array => [
                'action' => $r->action, 'from' => $r->from_status, 'to' => $r->to_status, 'actorId' => $r->actor_id, 'comment' => $r->comment,
                'at' => Instant::toJson(CarbonImmutable::parse((string) $r->at, 'UTC')),
            ])->all());
        });
    }

    // ─────────────── amendments ───────────────

    /**
     * Changes a published mark. Office staff and supervisors apply it at once; a teacher's request waits for a reviewer.
     * The old and new values, the reason and who approved are kept (R15.2).
     *
     * @param  AmendRequest  $r
     * @return array<string, mixed>
     */
    public function amend(string $markId, array $r): array
    {
        return TenantDB::transaction(function () use ($markId, $r): array {
            $m = Mark::query()->lockForUpdate()->find($markId) ?? throw new NotFoundProblem('Mark', $markId);
            $a = $this->load($m->assessment_id);
            if (! $m->published) {
                throw new ConflictProblem('mark-not-published', 'Edit the mark sheet instead: these marks are not published');
            }
            self::checkAmendment($a, $r);
            $me = $this->access->userId();
            $am = new MarkAmendment([
                'mark_id' => $m->id, 'old_value' => $m->value, 'old_special' => $m->special, 'new_value' => $r['newValue'] === null ? null : (string) $r['newValue']->toScale(2, RoundingMode::HalfUp),
                'new_special' => $r['special'], 'reason' => trim($r['reason']), 'actor_id' => $me, 'status' => 'PENDING',
            ]);
            $am->save();
            $this->audit->record('grading.mark.amend-request', 'Mark', $m->id, before: ['value' => Num::json($m->value), 'special' => $m->special],
                after: ['value' => Num::json($r['newValue']), 'special' => $r['special'], 'reason' => $r['reason']]);
            if (! $this->access->isTeacher()) {
                $this->apply($am, $m, $a, $me);
            }

            return self::amendmentDto($am->refresh());
        });
    }

    /** @return array<string, mixed> */
    public function decideAmendment(string $amendmentId, bool $approve, ?string $comment): array
    {
        return TenantDB::transaction(function () use ($amendmentId, $approve, $comment): array {
            $am = MarkAmendment::query()->lockForUpdate()->find($amendmentId) ?? throw new NotFoundProblem('Amendment', $amendmentId);
            $m = Mark::query()->lockForUpdate()->findOrFail($am->mark_id);
            $a = $this->load($m->assessment_id);
            if (! $this->access->isReviewer()) {
                throw new DomainProblem('reviewer-only', 'A supervisor decides amendment requests');
            }
            if ($am->status !== 'PENDING') {
                throw new ConflictProblem('invalid-transition', 'This request is already decided');
            }
            $me = $this->access->userId();
            if ($am->actor_id === $me) {
                throw new DomainProblem('four-eyes', 'A request is decided by someone other than who made it');
            }
            if ($approve) {
                if (! self::same($m->value, $am->old_value) || $m->special !== $am->old_special) {
                    throw new ConflictProblem('mark-conflict', 'The mark changed since the request was made');
                }
                $this->apply($am, $m, $a, $me);
            } else {
                $am->status = 'REJECTED';
                $am->approved_by = $me;
                $am->decided_at = $this->access->now();
                $am->save();
                $this->audit->record('grading.mark.amend-reject', 'Mark', $m->id, after: ['amendmentId' => $am->id, 'comment' => $comment]);
            }

            return self::amendmentDto($am->refresh());
        });
    }

    /** Applies an amendment decided on behalf of an appeal (R18.3). */
    public function amendForAppeal(string $markId, BigDecimal $newValue, string $reason, string $appealId): MarkAmendment
    {
        return TenantDB::transaction(function () use ($markId, $newValue, $reason, $appealId): MarkAmendment {
            $m = Mark::query()->lockForUpdate()->findOrFail($markId);
            $a = GradedAssessment::query()->findOrFail($m->assessment_id);
            $me = $this->access->userId();
            $am = new MarkAmendment([
                'mark_id' => $m->id, 'old_value' => $m->value, 'old_special' => $m->special, 'new_value' => (string) $newValue->toScale(2, RoundingMode::HalfUp),
                'new_special' => null, 'reason' => $reason, 'appeal_id' => $appealId, 'actor_id' => $me, 'status' => 'PENDING',
            ]);
            $am->save();
            $this->apply($am, $m, $a, $me);

            return $am;
        });
    }

    /** @return list<array<string, mixed>> */
    public function history(string $markId): array
    {
        return TenantDB::transaction(function () use ($markId): array {
            $m = Mark::query()->find($markId) ?? throw new NotFoundProblem('Mark', $markId);
            $this->load($m->assessment_id);

            return array_values(MarkAmendment::query()->where('mark_id', $m->id)->oldest('created_at')->get()->map(self::amendmentDto(...))->all());
        });
    }

    /** @return list<array<string, mixed>> */
    public function pendingAmendments(): array
    {
        if (! $this->access->isReviewer()) {
            return [];
        }

        return TenantDB::transaction(fn (): array => array_values(MarkAmendment::query()->where('status', 'PENDING')->oldest('created_at')->limit(200)->get()
            ->filter(function (MarkAmendment $am): bool {
                $m = Mark::query()->find($am->mark_id);
                $a = $m === null ? null : GradedAssessment::query()->find($m->assessment_id);

                return $a !== null && $this->access->seesAssessment($a);
            })->map(self::amendmentDto(...))->all()));
    }

    // ─────────────── online exams ───────────────

    /** Writes an online attempt's score (scaled to the assessment's maximum) while the batch is still open. */
    public function recordOnline(?string $assessmentId, string $studentId, BigDecimal $score, BigDecimal $maxScore): bool
    {
        $a = $assessmentId === null ? null : GradedAssessment::query()->lockForUpdate()->find($assessmentId);
        if ($a === null || ! self::editable($a)) {
            return false;
        }
        $max = BigDecimal::of($a->max_marks);
        $value = $maxScore->isZero() ? BigDecimal::zero()->toScale(2) : BigDecimal::min($score->multipliedBy($max)->dividedBy($maxScore, 2, RoundingMode::HalfUp), $max);
        $m = Mark::query()->where('assessment_id', $a->id)->where('student_id', $studentId)->lockForUpdate()->first();
        if ($m !== null && $m->source !== 'ONLINE' && ($m->value !== null || $m->special !== null)) {
            return false; // a teacher's entry wins
        }
        $target = $m ?? new Mark(['assessment_id' => $a->id, 'student_id' => $studentId]);
        $target->value = (string) $value->toScale(2, RoundingMode::HalfUp);
        $target->special = null;
        $target->source = 'ONLINE';
        $target->save();

        return true;
    }

    // ─────────────── helpers ───────────────

    public function load(string $id, bool $lock = false): GradedAssessment
    {
        $a = GradedAssessment::query()->when($lock, static fn ($q) => $q->lockForUpdate())->find($id);
        if ($a === null || ! $this->access->seesAssessment($a)) {
            throw new NotFoundProblem('Assessment', $id);
        }

        return $a;
    }

    public static function editable(GradedAssessment $a): bool
    {
        return in_array($a->batch_status, ['DRAFT', 'RETURNED'], true);
    }

    /** @return list<string> */
    public function roster(GradedAssessment $a): array
    {
        return $this->curriculum->roster($a->teaching_assignment_id, $a->held_on ?? $this->access->today());
    }

    private function canEnter(GradedAssessment $a): bool
    {
        return $this->curriculum->assignment($a->teaching_assignment_id)?->teacherId === $this->access->staffId()
            || (! $this->access->isTeacher() && $this->access->officeSees($a->branch_id, $a->subject_id));
    }

    /** @param AmendRequest $r */
    private static function checkAmendment(GradedAssessment $a, array $r): void
    {
        if (mb_strlen(trim($r['reason'])) < 5) {
            throw new DomainProblem('reason-required', 'Give a reason of at least 5 characters');
        }
        if ($r['newValue'] !== null && $r['special'] !== null) {
            throw new DomainProblem('value-and-special', 'Give a value or a special mark, not both');
        }
        if ($r['newValue'] === null && $r['special'] === null) {
            throw new DomainProblem('value-required', 'Give the new value or a special mark');
        }
        if ($r['newValue'] !== null && ($r['newValue']->isNegative() || $r['newValue']->isGreaterThan($a->max_marks))) {
            throw new DomainProblem('out-of-range', "The value is between 0 and {$a->max_marks}", ['max' => (float) $a->max_marks]);
        }
    }

    private function apply(MarkAmendment $am, Mark $m, GradedAssessment $a, string $approver): void
    {
        $old = $m->value;
        // The published-mark trigger lets this change through only while the flag is on (AT-7.4).
        $this->flags->with(SessionFlags::MARK_AMENDMENT, function () use ($m, $am): void {
            $m->value = $am->new_value;
            $m->special = $am->new_special;
            $m->save();
        });
        $am->status = 'APPLIED';
        $am->approved_by = $approver;
        $am->decided_at = $this->access->now();
        $am->save();
        $this->audit->record('grading.mark.amend', 'Mark', $m->id, before: ['value' => Num::json($old), 'special' => $am->old_special],
            after: ['value' => Num::json($m->value), 'special' => $m->special, 'reason' => $am->reason, 'appealId' => $am->appeal_id, 'approvedBy' => $approver]);
        $this->results->recomputeFor($a);
        $this->outbox->record(new GradeAmended($this->context->tenantId(), $m->id, $a->id, $m->student_id, Num::json($old), Num::json($m->value), $am->appeal_id, $m->special));
    }

    /** @return array<string, mixed> */
    private function sheetOf(GradedAssessment $a): array
    {
        $ms = [];
        foreach (Mark::query()->where('assessment_id', $a->id)->get() as $m) {
            $ms[$m->student_id] = $m;
        }
        $students = array_values(array_unique([...$this->roster($a), ...array_map(strval(...), array_keys($ms))]));
        $summaries = $this->people->studentSummaries($students);
        usort($summaries, static fn (StudentSummary $x, StudentSummary $y): int => strcmp((string) ($x->fullName['ar'] ?? ''), (string) ($y->fullName['ar'] ?? '')));
        $rows = array_map(static function (StudentSummary $s) use ($ms): array {
            $m = $ms[$s->id] ?? null;

            return [
                'markId' => $m?->id, 'student' => $s, 'value' => Num::json($m?->value), 'special' => $m?->special, 'comment' => $m?->comment, 'version' => $m?->version, 'source' => $m?->source,
            ];
        }, $summaries);
        $values = [];
        foreach ($ms as $m) {
            if ($m->value !== null) {
                $values[] = BigDecimal::of($m->value);
            }
        }
        $stats = ['average' => null, 'min' => null, 'max' => null, 'passRate' => null];
        if ($values !== []) {
            $sum = BigDecimal::zero();
            $passed = 0;
            $half = BigDecimal::of($a->max_marks)->dividedBy(2, 3);
            foreach ($values as $v) {
                $sum = $sum->plus($v);
                $passed += $v->isGreaterThanOrEqualTo($half) ? 1 : 0;
            }
            $stats = [
                'average' => Num::json($sum->dividedBy(count($values), 2, RoundingMode::HalfUp)), 'min' => Num::json(BigDecimal::min(...$values)),
                'max' => Num::json(BigDecimal::max(...$values)), 'passRate' => Num::json(BigDecimal::of($passed * 100)->dividedBy(count($values), 1, RoundingMode::HalfUp)),
            ];
        }

        return ['assessment' => self::dto($a), 'status' => $a->batch_status, 'etag' => '"'.$a->version.'"', 'rows' => $rows, 'stats' => $stats];
    }

    /** @return array<string, mixed> */
    public static function dto(GradedAssessment $a): array
    {
        return [
            'id' => $a->id, 'teachingAssignmentId' => $a->teaching_assignment_id, 'categoryKey' => CategoryKey::from($a->category_key)->value, 'gradingPeriodId' => $a->grading_period_id,
            'title' => Binding::show($a->title), 'heldOn' => $a->held_on?->toDateString(), 'maxMarks' => (float) $a->max_marks, 'examId' => $a->exam_id, 'sittingId' => $a->sitting_id,
            'source' => $a->source, 'batchStatus' => $a->batch_status, 'subjectId' => $a->subject_id, 'classSectionId' => $a->class_section_id,
            'electiveGroupId' => $a->elective_group_id, 'releaseOn' => $a->release_on?->toDateString(), 'reviewNote' => $a->review_note, 'version' => $a->version,
        ];
    }

    /** @return array<string, mixed> */
    private static function amendmentDto(MarkAmendment $am): array
    {
        return [
            'id' => $am->id, 'markId' => $am->mark_id, 'oldValue' => Num::json($am->old_value), 'oldSpecial' => $am->old_special, 'newValue' => Num::json($am->new_value),
            'newSpecial' => $am->new_special, 'reason' => $am->reason, 'appealId' => $am->appeal_id, 'actorId' => $am->actor_id, 'approvedBy' => $am->approved_by,
            'status' => $am->status, 'at' => $am->created_at === null ? null : Instant::toJson($am->created_at),
        ];
    }

    private static function same(?string $a, BigDecimal|string|null $b): bool
    {
        if ($a === null || $b === null) {
            return $a === null && $b === null;
        }

        return BigDecimal::of($a)->isEqualTo($b);
    }
}
