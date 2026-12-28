<?php

declare(strict_types=1);

namespace App\Modules\Content\Homework;

use App\Modules\Academic\AcademicApi;
use App\Modules\Content\Events\HomeworkAssigned;
use App\Modules\Content\Events\HomeworkGraded;
use App\Modules\Content\Events\HomeworkSubmitted;
use App\Modules\Content\Library\ContentService;
use App\Modules\Content\Models\Homework;
use App\Modules\Content\Models\Submission;
use App\Modules\Content\Support\ContentAccess;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\RichText\RichDocs;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * R7.1–R7.3 (Kotlin `HomeworkService`): homework for a teaching assignment's roster (or chosen students), submissions
 * with files, late policy and grading.
 *
 * @phpstan-type HomeworkInput array{teachingAssignmentId: string, title: array{ar: string, en: string|null}, body: array<string, mixed>|null, fileIds: list<string>, dueAt: CarbonImmutable, maxMarks: string|null, latePolicy: string|null, latePenaltyPctPerDay: string|null, allowResubmit: bool|null, targetClassIds: list<string>|null, targetStudentIds: list<string>|null}
 */
final readonly class HomeworkService
{
    public const array LATE_POLICIES = ['ACCEPT', 'ACCEPT_WITH_PENALTY', 'REJECT'];

    public const array STATUSES = ['OPEN', 'DUE_SOON', 'OVERDUE', 'CLOSED'];

    public function __construct(
        private ContentAccess $access,
        private AcademicApi $academic,
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private FilesApi $files,
        private ContentService $content,
        private OutboxWriter $outbox,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    private function branchOf(AssignmentInfo $a): string
    {
        $branch = $a->classSectionId === null ? null : $this->academic->classInfo($a->classSectionId)?->branchId;

        return $branch ?? $this->academic->year($a->academicYearId)->branchId ?? throw new NotFoundProblem('TeachingAssignment', $a->id);
    }

    /** @return list<string> the students the homework is for today: the roster, narrowed to the chosen students */
    private function targets(Homework $h): array
    {
        return $h->target_student_ids ?? $this->curriculum->roster($h->teaching_assignment_id, $this->access->today());
    }

    /**
     * Learners' homework: their class or elective groups, where the homework targets everyone or them.
     *
     * @param  list<string>  $studentIds
     * @return array<string, list<string>> homework id => the students it is for
     */
    private function forStudents(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $classes = $this->people->currentClasses($studentIds);
        $groups = $this->curriculum->electiveGroupsOfStudents($studentIds, $this->access->today());
        $classIds = array_values(array_unique(array_values($classes)));
        $groupIds = array_values(array_unique(array_merge([], ...array_values($groups))));
        if ($classIds === [] && $groupIds === []) {
            return [];
        }
        $list = Homework::query()->where(static function ($q) use ($classIds, $groupIds): void {
            $q->whereIn('class_section_id', $classIds)->orWhereIn('elective_group_id', $groupIds);
        })->get();
        $out = [];
        foreach ($list as $h) {
            $for = [];
            foreach ($studentIds as $s) {
                $inGroup = ($h->class_section_id !== null && ($classes[$s] ?? null) === $h->class_section_id)
                    || ($h->elective_group_id !== null && in_array($h->elective_group_id, $groups[$s] ?? [], true));
                if ($inGroup && ($h->target_student_ids === null || in_array($s, $h->target_student_ids, true))) {
                    $for[] = $s;
                }
            }
            if ($for !== []) {
                $out[$h->id] = $for;
            }
        }

        return $out;
    }

    private function canManage(Homework $h): bool
    {
        $me = $this->access->callerTeacherId();
        if ($me !== null && $me === $h->teacher_id) {
            return true;
        }
        if ($this->access->isOffice() && $this->access->officeSees($h->branch_id, $h->subject_id)) {
            return true;
        }

        // A teacher who now holds the assignment (after a reassignment) manages its homework.
        return $me !== null && $this->curriculum->assignment($h->teaching_assignment_id)?->teacherId === $me;
    }

    private function load(string $id): Homework
    {
        return Homework::query()->find($id) ?? throw new NotFoundProblem('Homework', $id);
    }

    /**
     * The caller's students the homework is for (empty for staff who manage it); 404 when not visible.
     *
     * @return list<string>
     */
    private function requireVisible(Homework $h): array
    {
        $students = $this->access->callerStudents();
        if ($students !== null) {
            return $this->forStudents($students)[$h->id] ?? throw new NotFoundProblem('Homework', $h->id);
        }
        if ($this->canManage($h)) {
            return [];
        }
        throw new NotFoundProblem('Homework', $h->id);
    }

    private static function status(Homework $h, CarbonImmutable $now): string
    {
        return match (true) {
            $h->due_at->isAfter($now->addHours(48)) => 'OPEN',
            $h->due_at->isAfter($now) => 'DUE_SOON',
            $h->late_policy === 'REJECT' => 'CLOSED',
            default => 'OVERDUE',
        };
    }

    /** @return CursorPage<array<string, mixed>> */
    public function list(?string $classId, ?string $studentId, ?string $status, ?string $cursor, ?int $limit): CursorPage
    {
        $size = max(1, min(200, $limit ?? 50));
        if ($cursor !== null && ! Str::isUuid($cursor)) {
            throw new DomainProblem('invalid-cursor', 'Malformed cursor');
        }
        $now = $this->access->now();
        $students = $this->access->callerStudents();
        $forWhom = [];
        if ($students !== null) {
            if ($studentId !== null && ! in_array($studentId, $students, true)) {
                throw new NotFoundProblem('Student', $studentId);
            }
            $forWhom = $this->forStudents($studentId !== null ? [$studentId] : $students);
            $candidates = $forWhom === [] ? [] : array_values(Homework::query()->whereIn('id', array_keys($forWhom))->get()->all());
        } else {
            $me = $this->access->callerTeacherId();
            if ($classId !== null) {
                $base = Homework::query()->where('class_section_id', $classId)->get()->all();
            } elseif (! $this->access->isOffice() && $me !== null) {
                $mine = array_map(static fn (AssignmentInfo $a): string => $a->id, $this->curriculum->activeAssignments($this->access->today(), $me));
                $base = Homework::query()->where(static function ($q) use ($me, $mine): void {
                    $q->where('teacher_id', $me)->orWhereIn('teaching_assignment_id', $mine);
                })->get()->all();
            } else {
                $base = Homework::query()->get()->all();
            }
            $candidates = array_values(array_filter($base, fn (Homework $h): bool => $this->canManage($h) && ($studentId === null || in_array($studentId, $this->targets($h), true))));
        }
        $list = array_values(array_filter($candidates, static fn (Homework $h): bool => ($classId === null || $h->class_section_id === $classId) && ($status === null || self::status($h, $now) === $status)));
        usort($list, static fn (Homework $a, Homework $b): int => [$b->due_at, $a->id] <=> [$a->due_at, $b->id]);
        $start = 0;
        if ($cursor !== null) {
            foreach ($list as $i => $h) {
                if ($h->id === strtolower($cursor)) {
                    $start = $i + 1;
                    break;
                }
            }
        }
        $page = array_slice($list, $start, $size + 1);
        $shown = array_slice($page, 0, $size);
        $ids = array_map(static fn (Homework $h): string => $h->id, $shown);
        $mine = [];
        if ($students !== null && $ids !== []) {
            $who = array_values(array_unique(array_merge([], ...array_values($forWhom))));
            foreach (Submission::query()->whereIn('homework_id', $ids)->whereIn('student_id', $who)->get() as $s) {
                $mine[$s->homework_id][] = $s;
            }
        }
        $counts = $students === null ? $this->submittedCounts($ids) : [];
        $last = $shown === [] ? null : $shown[count($shown) - 1]->id;

        return new CursorPage(
            array_map(fn (Homework $h): array => $this->dto($h, $now, false, $this->mySubmission($students, $forWhom[$h->id] ?? null, $mine[$h->id] ?? []), $students === null ? ($counts[$h->id] ?? 0) : null), $shown),
            count($page) > $size ? $last : null,
        );
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private function submittedCounts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (TenantDB::table('content_submission')->whereNull('deleted_at')->whereIn('homework_id', $ids)->groupBy('homework_id')->selectRaw('homework_id, count(*) as n')->get() as $r) {
            $out[(string) $r->homework_id] = (int) $r->n;
        }

        return $out;
    }

    /**
     * For a learner context with one student the homework is for, that student's status.
     *
     * @param  list<string>|null  $students
     * @param  list<string>|null  $applies
     * @param  list<Submission>  $subs
     */
    private function mySubmission(?array $students, ?array $applies, array $subs): ?string
    {
        if ($students === null || $applies === null || count($applies) !== 1) {
            return null;
        }
        foreach ($subs as $s) {
            if ($s->student_id === $applies[0]) {
                return match ($s->status) {
                    'GRADED' => 'GRADED',
                    'RETURNED' => 'RETURNED',
                    default => $s->late ? 'LATE' : 'SUBMITTED',
                };
            }
        }

        return 'NOT_SUBMITTED';
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $h = $this->load($id);
        $applies = $this->requireVisible($h);
        $students = $this->access->callerStudents();
        if ($students !== null) {
            $subs = $applies === [] ? [] : array_values(Submission::query()->where('homework_id', $h->id)->whereIn('student_id', $applies)->get()->all());

            return $this->dto($h, $this->access->now(), true, $this->mySubmission($students, $applies, $subs), null);
        }

        return $this->dto($h, $this->access->now(), true, null, $this->submittedCounts([$h->id])[$h->id] ?? 0);
    }

    /**
     * @param  HomeworkInput  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        return TenantDB::transaction(function () use ($b): array {
            $a = $this->curriculum->assignment($b['teachingAssignmentId']) ?? throw new NotFoundProblem('TeachingAssignment', $b['teachingAssignmentId']);
            $branch = $this->branchOf($a);
            $today = $this->access->today();
            if ($this->access->isOffice()) {
                if (! $this->access->officeSees($branch, $a->subjectId)) {
                    throw new NotFoundProblem('TeachingAssignment', $a->id);
                }
            } elseif ($this->access->callerTeacherId() !== $a->teacherId) {
                throw new NotFoundProblem('TeachingAssignment', $a->id);
            }
            if ($a->validFrom->isAfter($today) || ($a->validTo !== null && $a->validTo->isBefore($today))) {
                throw new DomainProblem('assignment-inactive', 'The teaching assignment is not active');
            }
            $fields = $this->validate($b, [], false);
            if ($b['targetClassIds'] !== null && $b['targetClassIds'] !== []) {
                if ($a->classSectionId === null || array_values(array_unique($b['targetClassIds'])) !== [$a->classSectionId]) {
                    throw new DomainProblem('target-class-mismatch', "Homework targets the assignment's class");
                }
            }
            $roster = $this->curriculum->roster($a->id, $today);
            $chosen = $b['targetStudentIds'] === null || $b['targetStudentIds'] === [] ? null : array_values(array_unique($b['targetStudentIds']));
            foreach ($chosen ?? [] as $s) {
                if (! in_array($s, $roster, true)) {
                    throw new DomainProblem('student-not-in-class', 'A chosen student is not taught by this assignment', ['studentId' => $s]);
                }
            }
            $h = Homework::query()->create([
                'teaching_assignment_id' => $a->id, 'teacher_id' => $a->teacherId, 'subject_id' => $a->subjectId, 'class_section_id' => $a->classSectionId,
                'elective_group_id' => $a->electiveGroupId, 'branch_id' => $branch, 'title' => Binding::store($b['title']), 'body' => $b['body'],
                'file_ids' => ContentService::distinct($b['fileIds']), 'due_at' => $b['dueAt'], 'max_marks' => $fields['maxMarks'], 'late_policy' => $fields['policy'],
                'late_penalty_pct_per_day' => $fields['penalty'], 'allow_resubmit' => $b['allowResubmit'] ?? false, 'target_student_ids' => $chosen,
            ]);
            $this->outbox->record(new HomeworkAssigned(
                $this->context->tenantId(), $h->id, Binding::show($h->title) ?? ['ar' => '', 'en' => null], $h->due_at, $chosen ?? $roster,
                $h->subject_id, $h->teacher_id, $h->teaching_assignment_id, $h->class_section_id, $h->max_marks,
            ));
            $this->audit->record('homework.create', 'Homework', $h->id);

            return $this->dto($h, $this->access->now(), true, null, 0);
        });
    }

    /**
     * @param  HomeworkInput  $b
     * @return array<string, mixed>
     */
    public function update(string $id, array $b, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($id, $b, $expected): array {
            $h = $this->load($id);
            if (! $this->canManage($h)) {
                throw new NotFoundProblem('Homework', $id);
            }
            $h->checkVersion($expected);
            if ($b['teachingAssignmentId'] !== $h->teaching_assignment_id) {
                throw new DomainProblem('assignment-immutable', 'Homework cannot move to another assignment');
            }
            $fields = $this->validate($b, [...$h->file_ids, ...RichDocs::fileIds($h->body)], true);
            $roster = $this->curriculum->roster($h->teaching_assignment_id, $this->access->today());
            $chosen = $b['targetStudentIds'] === null || $b['targetStudentIds'] === [] ? null : array_values(array_unique($b['targetStudentIds']));
            foreach ($chosen ?? [] as $s) {
                if (! in_array($s, $roster, true) && ! in_array($s, $h->target_student_ids ?? [], true)) {
                    throw new DomainProblem('student-not-in-class', 'A chosen student is not taught by this assignment', ['studentId' => $s]);
                }
            }
            $h->fill([
                'title' => Binding::store($b['title']), 'body' => $b['body'], 'file_ids' => ContentService::distinct($b['fileIds']), 'due_at' => $b['dueAt'],
                'max_marks' => $fields['maxMarks'], 'late_policy' => $fields['policy'], 'late_penalty_pct_per_day' => $fields['penalty'],
                'allow_resubmit' => $b['allowResubmit'] ?? $h->allow_resubmit, 'target_student_ids' => $chosen,
            ]);
            $h->isDirty() ? $h->save() : $h->touch();
            $this->audit->record('homework.update', 'Homework', $h->id);

            return $this->dto($h, $this->access->now(), true, null, $this->submittedCounts([$h->id])[$h->id] ?? 0);
        });
    }

    public function delete(string $id): void
    {
        TenantDB::transaction(function () use ($id): void {
            $h = $this->load($id);
            if (! $this->canManage($h)) {
                throw new NotFoundProblem('Homework', $id);
            }
            $subs = Submission::query()->where('homework_id', $h->id)->get();
            if ($subs->contains(static fn (Submission $s): bool => $s->status === 'GRADED')) {
                throw new ConflictProblem('homework-graded', 'Graded homework cannot be deleted');
            }
            foreach ($subs as $s) {
                $s->delete();
            }
            $h->delete();
            $this->audit->record('homework.delete', 'Homework', $h->id);
        });
    }

    /**
     * @param  HomeworkInput  $b
     * @param  list<string>  $knownFiles
     * @return array{maxMarks: string, policy: string, penalty: string}
     */
    private function validate(array $b, array $knownFiles, bool $allowPastDue): array
    {
        ContentService::validateTitle($b['title']);
        if (! $allowPastDue && ! $b['dueAt']->isAfter($this->access->now())) {
            throw new DomainProblem('due-in-past', 'The due time must be in the future');
        }
        $max = BigDecimal::of($b['maxMarks'] ?? '10')->toScale(2, RoundingMode::HalfUp);
        if ($max->isLessThanOrEqualTo(0) || $max->isGreaterThan(1000)) {
            throw new DomainProblem('invalid-max-marks', 'Maximum marks must be between 0 and 1000');
        }
        $policy = $b['latePolicy'] ?? 'ACCEPT';
        $penalty = BigDecimal::of($b['latePenaltyPctPerDay'] ?? '0')->toScale(2, RoundingMode::HalfUp);
        if ($policy === 'ACCEPT_WITH_PENALTY' && ($penalty->isLessThanOrEqualTo(0) || $penalty->isGreaterThan(100))) {
            throw new DomainProblem('invalid-penalty', 'The daily late penalty must be between 0 and 100 percent');
        }
        RichDocs::validate($b['body']);
        if (count($b['fileIds']) > 20) {
            throw new DomainProblem('too-many-files', 'At most 20 attachments');
        }
        foreach (array_diff(ContentService::distinct([...$b['fileIds'], ...RichDocs::fileIds($b['body'])]), $knownFiles) as $fid) {
            $this->files->requireOwnReadyFile($fid, FilePurpose::Content);
        }

        return ['maxMarks' => (string) $max, 'policy' => $policy, 'penalty' => $policy === 'ACCEPT_WITH_PENALTY' ? (string) $penalty : '0.00'];
    }

    /**
     * R7.2: a student (or their parent) hands in text and/or files; late rules and resubmission apply.
     *
     * @param  list<string>  $fileIds
     * @return array<string, mixed>
     */
    public function submit(string $id, ?string $text, array $fileIds, ?string $studentId): array
    {
        return TenantDB::transaction(function () use ($id, $text, $fileIds, $studentId): array {
            $h = $this->load($id);
            $students = $this->access->callerStudents() ?? throw new DomainProblem('learner-only', 'Only a student or their parent can submit homework');
            if ($studentId !== null) {
                $student = in_array($studentId, $students, true) ? $studentId : throw new NotFoundProblem('Student', $studentId);
            } elseif (count($students) === 1) {
                $student = $students[0];
            } else {
                throw new DomainProblem('student-required', 'Choose which child is submitting');
            }
            if (! in_array($student, $this->forStudents([$student])[$h->id] ?? [], true)) {
                throw new NotFoundProblem('Homework', $id);
            }
            $text = $text === null || trim($text) === '' ? null : trim($text);
            if ($text === null && $fileIds === []) {
                throw new DomainProblem('submission-empty', 'Write an answer or attach a file');
            }
            if (mb_strlen($text ?? '') > 20_000) {
                throw new DomainProblem('text-too-long', 'The answer is too long');
            }
            if (count($fileIds) > 10) {
                throw new DomainProblem('too-many-files', 'At most 10 files');
            }
            $now = $this->access->now();
            $late = $now->isAfter($h->due_at);
            $existing = Submission::query()->where('homework_id', $h->id)->where('student_id', $student)->lockForUpdate()->first();
            foreach (array_diff(ContentService::distinct($fileIds), $existing->file_ids ?? []) as $fid) {
                $this->files->requireOwnReadyFile($fid, FilePurpose::Submission);
            }
            $returned = $existing?->status === 'RETURNED';
            if ($late && $h->late_policy === 'REJECT' && ! $returned) {
                throw new DomainProblem('submission-closed', 'The due time has passed and late work is not accepted');
            }
            $user = $this->context->require()->userId;
            if ($existing === null) {
                $s = Submission::query()->create([
                    'homework_id' => $h->id, 'student_id' => $student, 'text' => $text, 'file_ids' => ContentService::distinct($fileIds), 'submitted_at' => $now,
                    'submitted_by' => $user, 'late' => $late, 'attempt' => 1, 'status' => 'SUBMITTED',
                ]);
            } else {
                if ($existing->status === 'GRADED') {
                    throw new ConflictProblem('already-graded', 'This homework is already graded');
                }
                if (! $returned && ! $h->allow_resubmit) {
                    throw new ConflictProblem('already-submitted', 'This homework was already submitted');
                }
                if (! $returned && $late) {
                    throw new ConflictProblem('resubmit-closed', 'Resubmission closes at the due time');
                }
                $existing->fill([
                    'text' => $text, 'file_ids' => ContentService::distinct($fileIds), 'submitted_at' => $now, 'submitted_by' => $user, 'late' => $late,
                    'attempt' => $existing->attempt + 1, 'status' => 'SUBMITTED', 'raw_marks' => null, 'marks' => null, 'penalty_applied' => null,
                ]);
                $existing->save();
                $s = $existing;
            }
            $this->audit->record('homework.submit', 'Submission', $s->id);
            $this->outbox->record(new HomeworkSubmitted($this->context->tenantId(), $h->id, $s->id, $student, $h->subject_id, $h->due_at, $now, $late));

            return $this->subDto($s, null);
        });
    }

    /** @return list<array<string, mixed>> */
    public function submissionsOf(string $id): array
    {
        $h = $this->load($id);
        $applies = $this->requireVisible($h);
        $query = Submission::query()->where('homework_id', $h->id);
        if ($this->access->callerStudents() !== null) {
            $query->whereIn('student_id', $applies);
        }
        $list = $query->oldest('submitted_at')->orderBy('id')->get()->all();
        $names = [];
        foreach ($this->people->studentSummaries(array_values(array_map(static fn (Submission $s): string => $s->student_id, $list))) as $sum) {
            $names[$sum->id] = $sum->fullName;
        }

        return array_values(array_map(fn (Submission $s): array => $this->subDto($s, $names[$s->student_id] ?? null), $list));
    }

    /**
     * Every target of the homework due in [from, to) that the caller may see, for reports; stops after `$max`.
     *
     * @return list<array{homework: Homework, studentId: string, submission: Submission|null}>
     */
    public function targetsForReport(CarbonImmutable $from, CarbonImmutable $to, int $max): array
    {
        $due = Homework::query()->where('due_at', '>=', $from)->where('due_at', '<', $to)->oldest('due_at')->orderBy('id')->get()->all();
        $students = $this->access->callerStudents();
        $mine = $students === null ? null : $this->forStudents($students);
        $visible = array_values(array_filter($due, fn (Homework $h): bool => $mine !== null ? isset($mine[$h->id]) : $this->canManage($h)));
        $handedIn = [];
        if ($visible !== []) {
            foreach (Submission::query()->whereIn('homework_id', array_map(static fn (Homework $h): string => $h->id, $visible))->get() as $s) {
                $handedIn[$s->homework_id][$s->student_id] = $s;
            }
        }
        $out = [];
        foreach ($visible as $h) {
            $by = $handedIn[$h->id] ?? [];
            // A student who handed in and has since left the class still counts.
            $who = $mine[$h->id] ?? array_values(array_unique([...$this->targets($h), ...array_map(strval(...), array_keys($by))]));
            foreach ($who as $student) {
                if (count($out) >= $max) {
                    return $out;
                }
                $out[] = ['homework' => $h, 'studentId' => $student, 'submission' => $by[$student] ?? null];
            }
        }

        return $out;
    }

    /**
     * R7.3: marks within the maximum, the late penalty applied on the raw marks, or a return for revision.
     *
     * @param  array<string, mixed>|null  $feedback
     * @return array<string, mixed>
     */
    public function grade(string $submissionId, ?string $marks, ?array $feedback, bool $returnForRevision): array
    {
        return TenantDB::transaction(function () use ($submissionId, $marks, $feedback, $returnForRevision): array {
            $s = Submission::query()->lockForUpdate()->find($submissionId) ?? throw new NotFoundProblem('Submission', $submissionId);
            $h = $this->load($s->homework_id);
            if (! $this->canManage($h)) {
                throw new NotFoundProblem('Submission', $submissionId);
            }
            RichDocs::validate($feedback);
            $now = $this->access->now();
            $s->feedback = $feedback;
            $s->graded_at = $now;
            $s->graded_by = $this->context->require()->userId;
            if ($returnForRevision) {
                $s->status = 'RETURNED';
                $s->raw_marks = null;
                $s->marks = null;
                $s->penalty_applied = null;
            } else {
                if ($marks === null) {
                    throw new DomainProblem('marks-required', 'Enter the marks');
                }
                $raw = BigDecimal::of($marks)->toScale(2, RoundingMode::HalfUp);
                $maxMarks = BigDecimal::of($h->max_marks);
                if ($raw->isNegative() || $raw->isGreaterThan($maxMarks)) {
                    throw new DomainProblem('marks-out-of-range', 'Marks must be between 0 and '.$maxMarks->strippedOfTrailingZeros());
                }
                $pct = BigDecimal::zero();
                if ($s->late && $h->late_policy === 'ACCEPT_WITH_PENALTY') {
                    $seconds = $s->submitted_at->getTimestamp() - $h->due_at->getTimestamp();
                    $days = intdiv($seconds + 86_399, 86_400);
                    $pct = BigDecimal::of($h->late_penalty_pct_per_day)->multipliedBy($days);
                    if ($pct->isGreaterThan(100)) {
                        $pct = BigDecimal::of(100);
                    }
                }
                $final = $raw->multipliedBy(BigDecimal::of(100)->minus($pct))->dividedBy(100, 2, RoundingMode::HalfUp);
                $s->raw_marks = (string) $raw;
                $s->marks = (string) $final;
                $s->penalty_applied = (string) $raw->minus($final);
                $s->status = 'GRADED';
                $this->outbox->record(new HomeworkGraded($this->context->tenantId(), $h->id, $s->id, $s->student_id, $h->subject_id, $h->teaching_assignment_id, (string) $final, $h->max_marks, $now));
            }
            $s->save();
            $this->audit->record('homework.grade', 'Submission', $s->id, after: ['marks' => $s->marks, 'status' => $s->status]);

            return $this->subDto($s, $this->people->studentSummaries([$s->student_id])[0]->fullName ?? null);
        });
    }

    /** Files of homework the caller may see, or of submissions they handed in or manage. Null when no homework uses the file. */
    public function canReadFile(string $fileId): ?bool
    {
        $id = strtolower($fileId);
        $hw = TenantDB::table('content_homework')->whereNull('deleted_at')
            ->where(static fn ($q) => $q->whereJsonContains('file_ids', $id)->orWhere('body', 'like', '%'.$id.'%'))->pluck('id')->all();
        $subs = TenantDB::table('content_submission')->whereNull('deleted_at')->whereJsonContains('file_ids', $id)->pluck('id')->all();
        if ($hw === [] && $subs === []) {
            return null;
        }
        foreach (Homework::query()->whereIn('id', $hw)->get() as $h) {
            try {
                $this->requireVisible($h);

                return true;
            } catch (NotFoundProblem) {
            }
        }
        $students = $this->access->callerStudents();
        foreach (Submission::query()->whereIn('id', $subs)->get() as $s) {
            if ($students !== null ? in_array($s->student_id, $students, true) : (($h = Homework::query()->find($s->homework_id)) !== null && $this->canManage($h))) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function dto(Homework $h, CarbonImmutable $now, bool $withBody, ?string $mine, ?int $submitted): array
    {
        $learner = $this->access->callerStudents() !== null;

        return [
            'id' => $h->id, 'teachingAssignmentId' => $h->teaching_assignment_id, 'subjectId' => $h->subject_id, 'teacherId' => $h->teacher_id,
            'title' => Binding::show($h->title), 'body' => $withBody ? $h->body : null, 'fileIds' => $h->file_ids,
            'attachments' => $withBody ? $this->content->attachments(ContentService::distinct([...$h->file_ids, ...RichDocs::fileIds($h->body)])) : null,
            'dueAt' => Instant::toJson($h->due_at), 'maxMarks' => (float) $h->max_marks, 'latePolicy' => $h->late_policy,
            'latePenaltyPctPerDay' => (float) $h->late_penalty_pct_per_day, 'allowResubmit' => $h->allow_resubmit,
            'targetClassIds' => $h->class_section_id === null ? [] : [$h->class_section_id], 'targetStudentIds' => $learner ? null : $h->target_student_ids,
            'status' => self::status($h, $now), 'mySubmissionStatus' => $mine, 'submittedCount' => $submitted, 'version' => $h->currentVersion(),
        ];
    }

    /**
     * @param  array<array-key, mixed>|null  $name
     * @return array<string, mixed>
     */
    private function subDto(Submission $s, ?array $name): array
    {
        return [
            'id' => $s->id, 'homeworkId' => $s->homework_id, 'studentId' => $s->student_id, 'studentName' => Binding::show($name), 'text' => $s->text,
            'fileIds' => $s->file_ids, 'attachments' => $this->content->attachments($s->file_ids), 'submittedAt' => Instant::toJson($s->submitted_at),
            'late' => $s->late, 'attempt' => $s->attempt, 'rawMarks' => $s->raw_marks === null ? null : (float) $s->raw_marks, 'marks' => $s->marks === null ? null : (float) $s->marks,
            'penaltyApplied' => $s->penalty_applied === null ? null : (float) $s->penalty_applied, 'feedback' => $s->feedback, 'status' => $s->status, 'version' => $s->currentVersion(),
        ];
    }
}
