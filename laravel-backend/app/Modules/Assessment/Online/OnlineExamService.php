<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Online;

use App\Modules\Academic\AcademicApi;
use App\Modules\Assessment\Events\AttemptGraded;
use App\Modules\Assessment\Exams\ExamService;
use App\Modules\Assessment\Exams\SplitMix64;
use App\Modules\Assessment\Models\Attempt;
use App\Modules\Assessment\Models\Exam;
use App\Modules\Assessment\Models\ExamQuestion;
use App\Modules\Assessment\Models\ExamVariant;
use App\Modules\Assessment\Models\Question;
use App\Modules\Assessment\Models\Sitting;
use App\Modules\Assessment\Models\SittingAccommodation;
use App\Modules\Assessment\Questions\ImportText;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Online exams (Kotlin `OnlineExamService`, M14, ADR-0018). The server owns the clock: an attempt's deadline is fixed when
 * it starts (duration plus any extra time, never past the window); answers saved from the client's journal are accepted
 * while the clock plus the offline grace allows; a sweeper submits attempts nobody submitted. Answers are kept per
 * client sequence, so a replayed or reordered journal never overwrites a newer answer with an older one.
 *
 * @phpstan-type SittingInput array{assessmentId: string|null, title: array<string, string|null>|null, classIds: list<string>, windowStart: CarbonImmutable, windowEnd: CarbonImmutable, durationMinutes: int|null, shuffleQuestions: bool|null, shuffleOptions: bool|null, maxAttempts: int|null, offlineGraceSeconds: int|null, showResultsAt: CarbonImmutable|null}
 * @phpstan-type AnswerInput array{examQuestionId: string, clientSeq: int, clientSavedAt: CarbonImmutable, response: array<string, mixed>}
 * @phpstan-type EventInput array{kind: string, at: CarbonImmutable, detail: array<string, mixed>|null}
 * @phpstan-type AccommodationInput array{studentId: string, extraMinutes: int, makeUpWindowStart: CarbonImmutable|null, makeUpWindowEnd: CarbonImmutable|null}
 * @phpstan-type EssayGrade array{examQuestionId: string, marks: string, rubricScores: array<string, string>|null, feedback: string|null}
 * @phpstan-type Saved array{response: array<string, mixed>, clientSeq: int, autoMarks: string|null, needsManual: bool, manualMarks: string|null, feedback: string|null}
 */
final readonly class OnlineExamService
{
    public const array INTEGRITY_KINDS = ['FOCUS_LOST', 'FOCUS_RETURNED', 'APP_BACKGROUNDED', 'NEW_DEVICE', 'PASTE', 'SCREENSHOT', 'NETWORK_LOST', 'NETWORK_RESTORED'];

    /** Events that count as an integrity flag on the monitor ("returned" and "restored" only close an episode). */
    private const array FLAGGED = ['FOCUS_LOST', 'APP_BACKGROUNDED', 'NEW_DEVICE', 'PASTE', 'SCREENSHOT'];

    /** A device silent this long may take an open attempt over (R14.4). */
    public const int TAKEOVER_AFTER_SECONDS = 120;

    private const string ANSWERS = 'assessment_attempt_answer';

    public function __construct(
        private ExamService $exams,
        private AssessmentAccess $access,
        private AcademicApi $academic,
        private PeopleApi $people,
        private AuditTrail $audit,
        private OutboxWriter $outbox,
        private TenantContext $context,
    ) {}

    // ─────────────── sittings ───────────────

    /** @return list<array<string, mixed>> */
    public function sittingsOf(string $examId): array
    {
        return TenantDB::transaction(function () use ($examId): array {
            $e = $this->exams->loadVisible($examId);

            return array_values(array_map(fn (Sitting $s): array => $this->dto($s, $e), Sitting::query()->where('exam_id', $e->id)->orderBy('window_start')->get()->all()));
        });
    }

    /**
     * @param  SittingInput  $w
     * @return array<string, mixed>
     */
    public function schedule(string $examId, array $w): array
    {
        return TenantDB::transaction(function () use ($examId, $w): array {
            $e = $this->exams->loadVisible($examId);
            if ($e->status !== 'APPROVED') {
                throw new DomainProblem('exam-not-approved', 'Only an approved exam can be scheduled');
            }
            if ($e->mode === 'PAPER') {
                throw new DomainProblem('exam-not-online', 'This exam is set for paper only');
            }
            if (! $w['windowEnd']->gt($w['windowStart'])) {
                throw new DomainProblem('invalid-window', 'The window must end after it starts');
            }
            if ($w['windowStart']->diffInSeconds($w['windowEnd']) > 14 * 86400) {
                throw new DomainProblem('invalid-window', 'A window is at most 14 days');
            }
            $classIds = $this->checkClasses($e, $w['classIds']);
            $s = Sitting::query()->create([
                'exam_id' => $e->id, 'assessment_id' => $w['assessmentId'], 'title' => $w['title'] ?? $e->title, 'class_ids' => $classIds,
                'window_start' => $w['windowStart'], 'window_end' => $w['windowEnd'], 'duration_min' => self::clamp($w['durationMinutes'] ?? $e->duration_min, 1, 600),
                'shuffle_questions' => $w['shuffleQuestions'] ?? $e->shuffle_questions, 'shuffle_options' => $w['shuffleOptions'] ?? $e->shuffle_options,
                'max_attempts' => self::clamp($w['maxAttempts'] ?? 1, 1, 10), 'offline_grace_seconds' => self::clamp($w['offlineGraceSeconds'] ?? 120, 0, 3600),
                'show_results_at' => $w['showResultsAt'], 'seed' => random_int(PHP_INT_MIN, PHP_INT_MAX),
            ]);
            $this->audit->record('exams.sitting.schedule', 'Sitting', $s->id, after: [
                'examId' => $e->id, 'classIds' => $classIds, 'windowStart' => Instant::toJson($s->window_start), 'windowEnd' => Instant::toJson($s->window_end),
            ]);

            return $this->dto($s, $e);
        });
    }

    /** @param list<AccommodationInput> $list */
    public function setAccommodations(string $sittingId, array $list): void
    {
        TenantDB::transaction(function () use ($sittingId, $list): void {
            $s = $this->loadSittingForStaff($sittingId);
            $roster = array_flip($this->roster($s));
            foreach ($list as $a) {
                if (! isset($roster[$a['studentId']])) {
                    throw new DomainProblem('student-not-in-sitting', "A student is not in this sitting's classes", ['studentId' => $a['studentId']]);
                }
                if ($a['extraMinutes'] < 0 || $a['extraMinutes'] > 600) {
                    throw new DomainProblem('invalid-extra-time', 'Extra time is 0 to 600 minutes');
                }
                $start = $a['makeUpWindowStart'];
                $end = $a['makeUpWindowEnd'];
                if (($start === null) !== ($end === null) || ($start !== null && $end !== null && ! $end->gt($start))) {
                    throw new DomainProblem('invalid-window', 'A make-up window needs a start before its end');
                }
            }
            $existing = [];
            foreach (SittingAccommodation::query()->where('sitting_id', $s->id)->get() as $a) {
                $existing[$a->student_id] = $a;
            }
            $wanted = [];
            foreach ($list as $a) {
                $wanted[$a['studentId']] = $a;
            }
            foreach ($existing as $student => $a) {
                if (! isset($wanted[$student])) {
                    $a->delete();
                }
            }
            foreach ($wanted as $student => $w) {
                $a = $existing[$student] ?? new SittingAccommodation(['sitting_id' => $s->id, 'student_id' => $student]);
                $a->extra_minutes = $w['extraMinutes'];
                $a->makeup_start = $w['makeUpWindowStart'];
                $a->makeup_end = $w['makeUpWindowEnd'];
                $a->save();
            }
            $this->audit->record('exams.sitting.accommodations', 'Sitting', $s->id, after: ['students' => array_keys($wanted)]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function monitor(string $sittingId): array
    {
        return TenantDB::transaction(function () use ($sittingId): array {
            $s = $this->loadSittingForStaff($sittingId);
            $total = $this->totalQuestions($s);
            $latest = [];
            foreach (Attempt::query()->where('sitting_id', $s->id)->orderBy('number')->get() as $a) {
                $latest[$a->student_id] = $a;
            }
            $answered = $this->answeredCounts(array_values(array_map(static fn (Attempt $a): string => $a->id, $latest)));
            $students = array_values(array_unique([...$this->roster($s), ...array_map(strval(...), array_keys($latest))]));
            $names = [];
            foreach ($this->people->studentSummaries($students) as $sum) {
                $names[$sum->id] = $sum->fullName;
            }
            $rows = array_map(function (string $st) use ($latest, $names, $total, $answered): array {
                $a = $latest[$st] ?? null;

                return $a === null
                    ? self::statusRow(null, $st, $names[$st] ?? null, 'NOT_STARTED', 0, $total, 0, null, null, null, null)
                    : self::statusRow($a->id, $st, $names[$st] ?? null, $a->status, $answered[$a->id] ?? 0, $total, $a->integrity_flags, $a->last_seen_at, $a->score, $a->max_score, $a->variant_label);
            }, $students);
            usort($rows, static fn (array $x, array $y): int => strcmp(self::nameAr($x['studentName']), self::nameAr($y['studentName'])));

            return $rows;
        });
    }

    /**
     * Sittings the calling student can see: their class's, from a week before the window until a week after it closes.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(): array
    {
        return TenantDB::transaction(fn (): array => $this->visibleTo($this->callerStudent()));
    }

    /**
     * The same list for a guardian about their child: when the exams are and whether they were handed in, not the attempts.
     *
     * @return list<array<string, mixed>>
     */
    public function ofStudent(string $studentId): array
    {
        $scope = $this->access->scope();
        $allowed = match ($scope->kind) {
            AccessScope::CHILDREN => in_array($studentId, $scope->studentIds, true),
            AccessScope::SELF => $scope->personId === $studentId,
            default => false,
        };
        if (! $allowed) {
            throw new NotFoundProblem('Student', $studentId);
        }

        return TenantDB::transaction(fn (): array => array_map(static fn (array $d): array => [...$d, 'myAttemptId' => null], $this->visibleTo($studentId)));
    }

    /** @return list<array<string, mixed>> */
    private function visibleTo(string $student): array
    {
        $classId = $this->people->currentClasses([$student])[$student] ?? null;
        if ($classId === null) {
            return [];
        }
        $now = $this->access->now();
        $list = Sitting::query()->whereJsonContains('class_ids', $classId)
            ->where('window_start', '<', $now->addDays(7))
            ->where(static fn ($q) => $q->where('window_end', '>', $now->subDays(7))->orWhereExists(static fn ($x) => $x->from('assessment_sitting_accommodation as a')
                ->whereColumn('a.sitting_id', 'assessment_sitting.id')->whereColumn('a.tenant_id', 'assessment_sitting.tenant_id')
                ->where('a.student_id', $student)->whereNull('a.deleted_at')->where('a.makeup_end', '>', $now)))
            ->orderBy('window_start')->get()->all();
        $examIds = array_values(array_unique(array_map(static fn (Sitting $s): string => $s->exam_id, $list)));
        $exams = Exam::query()->whereIn('id', $examIds)->get()->keyBy('id')->all();

        return array_values(array_map(function (Sitting $s) use ($exams, $student): array {
            $mine = Attempt::query()->where('sitting_id', $s->id)->where('student_id', $student)->orderByDesc('number')->first();

            return [...$this->dto($s, $exams[$s->exam_id]), 'myAttemptStatus' => $mine === null ? 'NOT_STARTED' : $mine->status, 'myAttemptId' => $mine?->id];
        }, $list));
    }

    // ─────────────── attempts ───────────────

    /** @return array<string, mixed> */
    public function start(string $sittingId, ?string $deviceId): array
    {
        $student = $this->callerStudent();

        return TenantDB::transaction(function () use ($sittingId, $deviceId, $student): array {
            $s = Sitting::query()->lockForUpdate()->find($sittingId) ?? throw new NotFoundProblem('Sitting', $sittingId);
            $classId = $this->people->currentClasses([$student])[$student] ?? null;
            if ($classId === null || ! in_array($classId, $s->class_ids, true)) {
                throw new NotFoundProblem('Sitting', $sittingId);
            }
            $now = $this->access->now();
            $device = $deviceId === null ? null : (mb_substr(trim($deviceId), 0, 120) ?: null);
            /** @var list<Attempt> $previous */
            $previous = array_values(Attempt::query()->where('sitting_id', $s->id)->where('student_id', $student)->orderBy('number')->get()->all());
            foreach ($previous as $open) {
                if ($open->status !== 'IN_PROGRESS' || $this->closeIfOverdue($open, $s, $now)) {
                    continue;
                }
                if ($open->device_id !== null && $device !== null && $open->device_id !== $device) {
                    // R14.4: one active session. A device silent for two minutes may be taken over (logged as NEW_DEVICE).
                    if ($open->last_seen_at->diffInSeconds($now) < self::TAKEOVER_AFTER_SECONDS) {
                        throw new ConflictProblem('attempt-active-elsewhere', 'This exam is open on another device');
                    }
                    $this->log($open, [['kind' => 'NEW_DEVICE', 'at' => $now, 'detail' => ['previous' => hash('sha256', $open->device_id)]]]);
                    $open->device_id = $device;
                }
                $open->last_seen_at = $now;
                $open->save();

                return $this->paper($open, $s);
            }
            $acc = SittingAccommodation::query()->where('sitting_id', $s->id)->where('student_id', $student)->first();
            $inWindow = ! $now->lt($s->window_start) && $now->lt($s->window_end);
            $inMakeup = $acc?->makeup_start !== null && $acc->makeup_end !== null && ! $now->lt($acc->makeup_start) && $now->lt($acc->makeup_end);
            if (! $inWindow && ! $inMakeup) {
                throw new DomainProblem($now->lt($s->window_start) ? 'sitting-not-open' : 'sitting-closed', 'The exam is not open now', [
                    'windowStart' => Instant::toJson($s->window_start), 'windowEnd' => Instant::toJson($s->window_end),
                ]);
            }
            if (count($previous) >= $s->max_attempts) {
                throw new ConflictProblem('no-attempts-left', 'No attempts are left for this exam');
            }
            $windowEnd = $inWindow ? $s->window_end : $acc->makeup_end;
            $deadline = $now->addMinutes($s->duration_min + ($acc->extra_minutes ?? 0));
            if ($deadline->gt($windowEnd)) {
                $deadline = $windowEnd;
            }
            $e = Exam::query()->findOrFail($s->exam_id);
            $label = $this->variantFor($s, $e, $student);
            $a = Attempt::query()->create([
                'sitting_id' => $s->id, 'student_id' => $student, 'number' => count($previous) + 1, 'variant_label' => $label, 'status' => 'IN_PROGRESS',
                'device_id' => $device, 'user_id' => $this->context->require()->userId, 'started_at' => $now, 'deadline_at' => $deadline, 'last_seen_at' => $now,
                'max_score' => $e->total_marks,
            ]);
            $this->audit->record('exams.attempt.start', 'Attempt', $a->id, after: ['sittingId' => $s->id, 'studentId' => $student, 'variant' => $label, 'deadlineAt' => Instant::toJson($deadline)]);

            return $this->paper($a, $s);
        });
    }

    /** @return array<string, mixed> */
    public function resume(string $attemptId): array
    {
        return TenantDB::transaction(function () use ($attemptId): array {
            $a = $this->loadOwnAttempt($attemptId);
            $s = Sitting::query()->findOrFail($a->sitting_id);
            $now = $this->access->now();
            if ($a->status === 'IN_PROGRESS' && ! $this->closeIfOverdue($a, $s, $now)) {
                $a->last_seen_at = $now;
                $a->save();
            }

            return $this->paper($a, $s);
        });
    }

    /**
     * Saves answers from the client's journal. A closed attempt answers 409, keeping its auto-submission.
     *
     * @param  list<AnswerInput>  $items
     * @return array{acknowledged: \stdClass, serverTime: string, deadlineAt: string}
     */
    public function save(string $attemptId, array $items, ?string $deviceId): array
    {
        if (count($items) > 100) {
            throw new DomainProblem('too-many-answers', 'At most 100 answers per request');
        }
        $result = TenantDB::transaction(function () use ($attemptId, $items, $deviceId): ?array {
            $a = $this->loadOwnAttempt($attemptId, lock: true);
            $s = Sitting::query()->findOrFail($a->sitting_id);
            $now = $this->access->now();
            self::checkDevice($a, $deviceId);
            if ($a->status !== 'IN_PROGRESS' || $this->closeIfOverdue($a, $s, $now)) {
                return null;
            }
            $acked = $this->upsert($a, $s, $items, $now);
            $a->last_seen_at = $now;
            $a->save();

            return ['acknowledged' => (object) $acked, 'serverTime' => Instant::toJson($now), 'deadlineAt' => Instant::toJson($a->deadline_at)];
        });
        if ($result === null) {
            throw new ConflictProblem('attempt-closed', 'This attempt is already submitted');
        }

        return $result;
    }

    /** @param list<EventInput> $events */
    public function logEvents(string $attemptId, array $events, ?string $deviceId): void
    {
        if (count($events) > 200) {
            throw new DomainProblem('too-many-events', 'At most 200 events per request');
        }
        TenantDB::transaction(function () use ($attemptId, $events, $deviceId): void {
            $a = $this->loadOwnAttempt($attemptId, lock: true);
            self::checkDevice($a, $deviceId);
            $this->log($a, $events);
            $a->save();
        });
    }

    /**
     * @param  list<AnswerInput>  $items
     * @return array<string, mixed>
     */
    public function submit(string $attemptId, array $items, ?string $deviceId): array
    {
        if (count($items) > 500) {
            throw new DomainProblem('too-many-answers', 'At most 500 answers');
        }

        return TenantDB::transaction(function () use ($attemptId, $items, $deviceId): array {
            $a = $this->loadOwnAttempt($attemptId, lock: true);
            $s = Sitting::query()->findOrFail($a->sitting_id);
            if ($a->status !== 'IN_PROGRESS') {
                return $this->row($a, $this->totalQuestions($s)); // a repeated submit returns the stored result
            }
            self::checkDevice($a, $deviceId);
            $now = $this->access->now();
            if ($now->gt($a->deadline_at->addSeconds($s->offline_grace_seconds))) {
                $this->finalize($a, $s, 'AUTO_SUBMITTED', $a->deadline_at);
            } else {
                $this->upsert($a, $s, $items, $now);
                $this->finalize($a, $s, 'SUBMITTED', $now);
            }

            return $this->row($a, $this->totalQuestions($s));
        });
    }

    /** Submits every attempt of the current tenant whose deadline and grace have passed; returns how many. */
    public function autoSubmitDue(CarbonImmutable $now): int
    {
        return TenantDB::transaction(function () use ($now): int {
            $due = TenantDB::table('assessment_attempt', 'a')->join('assessment_sitting as s', static fn ($j) => $j->on('s.id', '=', 'a.sitting_id')->on('s.tenant_id', '=', 'a.tenant_id'))
                ->where('a.status', 'IN_PROGRESS')->whereNull('a.deleted_at')
                ->whereRaw('date_add(a.deadline_at, interval s.offline_grace_seconds second) < ?', [Instant::toDb($now)])
                ->limit(500)->lockForUpdate()->pluck('a.id')->all();
            foreach ($due as $id) {
                $a = Attempt::query()->whereKey($id)->firstOrFail();
                $this->finalize($a, Sitting::query()->findOrFail($a->sitting_id), 'AUTO_SUBMITTED', $a->deadline_at);
            }

            return count($due);
        });
    }

    // ─────────────── essay grading ───────────────

    /** @return list<array<string, mixed>> */
    public function gradingQueue(?string $sittingId): array
    {
        return TenantDB::transaction(function () use ($sittingId): array {
            $sittingIds = $sittingId !== null ? [$this->loadSittingForStaff($sittingId)->id] : $this->visibleSittingIds();
            if ($sittingIds === []) {
                return [];
            }
            $rows = TenantDB::table(self::ANSWERS, 'aa')
                ->join('assessment_attempt as a', static fn ($j) => $j->on('a.id', '=', 'aa.attempt_id')->on('a.tenant_id', '=', 'aa.tenant_id'))
                ->where('aa.needs_manual', true)->whereNull('aa.manual_marks')->whereIn('a.status', ['SUBMITTED', 'AUTO_SUBMITTED'])->whereNull('a.deleted_at')
                ->whereIn('a.sitting_id', $sittingIds)->oldest('a.submitted_at')->orderBy('aa.exam_question_id')->limit(500)
                ->get(['a.id as attempt_id', 'a.sitting_id', 'a.variant_label', 'aa.exam_question_id', 'aa.response', 'aa.manual_marks'])->all();

            return $this->essayItems(array_values(array_map(static fn (object $r): array => (array) $r, $rows)));
        });
    }

    /** @param EssayGrade $g */
    public function gradeEssay(string $attemptId, array $g): void
    {
        TenantDB::transaction(function () use ($attemptId, $g): void {
            $a = Attempt::query()->lockForUpdate()->find($attemptId) ?? throw new NotFoundProblem('Attempt', $attemptId);
            $s = $this->loadSittingForStaff($a->sitting_id);
            if ($a->status === 'IN_PROGRESS') {
                throw new ConflictProblem('attempt-open', 'The attempt is still in progress');
            }
            $key = null;
            foreach ($this->keyOf($s, $a->variant_label) as $k) {
                if (($k['examQuestionId'] ?? null) === $g['examQuestionId']) {
                    $key = $k;
                }
            }
            if ($key === null) {
                throw new NotFoundProblem('Question', $g['examQuestionId']);
            }
            $max = BigDecimal::of(self::decimal($key['marks'] ?? 0));
            $marks = BigDecimal::of($g['marks']);
            if ($marks->isNegative() || $marks->isGreaterThan($max)) {
                $maxOut = (float) (string) $max;
                throw new DomainProblem('invalid-marks', 'Marks are between 0 and '.$max, ['max' => $maxOut]);
            }
            foreach ($g['rubricScores'] ?? [] as $v) {
                if (BigDecimal::of($v)->isNegative()) {
                    throw new DomainProblem('invalid-marks', 'Rubric scores are zero or more');
                }
            }
            if (mb_strlen($g['feedback'] ?? '') > 4000) {
                throw new DomainProblem('feedback-too-long', 'Feedback is at most 4000 characters');
            }
            $me = $this->access->userId();
            $now = Instant::toDb($this->access->now());
            $rubric = $g['rubricScores'] === null ? null : json_encode((object) array_map(static fn (string $v): float => (float) $v, $g['rubricScores']), JSON_THROW_ON_ERROR);
            $feedback = $g['feedback'] === null ? null : (trim($g['feedback']) ?: null);
            $scaled = (string) $marks->toScale(2, RoundingMode::HalfUp);
            $updated = TenantDB::table(self::ANSWERS)->where('attempt_id', $a->id)->where('exam_question_id', $g['examQuestionId'])->update([
                'manual_marks' => $scaled, 'rubric_scores' => $rubric, 'feedback' => $feedback, 'graded_by' => $me, 'graded_at' => $now, 'needs_manual' => true,
            ]);
            if ($updated === 0) {
                // Nothing was answered: a teacher may still record marks (an answer handed in on paper).
                TenantDB::insert(self::ANSWERS, [
                    'attempt_id' => $a->id, 'exam_question_id' => $g['examQuestionId'], 'response' => '{}', 'client_seq' => 0, 'client_saved_at' => Instant::toDb($a->started_at),
                    'saved_at' => $now, 'auto_marks' => null, 'needs_manual' => true, 'manual_marks' => $scaled, 'rubric_scores' => $rubric, 'feedback' => $feedback,
                    'graded_by' => $me, 'graded_at' => $now,
                ]);
            }
            $this->audit->record('exams.attempt.essay-grade', 'Attempt', $a->id, after: ['examQuestionId' => $g['examQuestionId'], 'marks' => (float) $scaled]);
            $this->rescore($a, $s);
        });
    }

    // ─────────────── internals ───────────────

    /**
     * Stores the newest answer per question; returns the stored sequence per question sent.
     *
     * @param  list<AnswerInput>  $items
     * @return array<string, int>
     */
    private function upsert(Attempt $a, Sitting $s, array $items, CarbonImmutable $now): array
    {
        if ($items === []) {
            return [];
        }
        $known = array_flip(array_map(static fn (array $k): string => self::str($k['examQuestionId'] ?? null), $this->keyOf($s, $a->variant_label)));
        // The client's clock may be off: a save stamped a little after the deadline (but sent within the grace) counts.
        $latestSave = $a->deadline_at->addSeconds(30);
        $best = [];
        foreach ($items as $it) {
            if (! isset($known[$it['examQuestionId']]) || $it['clientSeq'] < 0 || $it['clientSavedAt']->gt($latestSave)) {
                continue;
            }
            if (strlen(self::json($it['response'])) > 20_000) {
                throw new DomainProblem('answer-too-long', 'An answer is too long', ['examQuestionId' => $it['examQuestionId']]);
            }
            // The highest sequence per question wins inside the batch as well.
            if (! isset($best[$it['examQuestionId']]) || $best[$it['examQuestionId']]['clientSeq'] < $it['clientSeq']) {
                $best[$it['examQuestionId']] = $it;
            }
        }
        foreach ($best as $qid => $it) {
            $row = [
                'response' => self::json($it['response']), 'client_seq' => $it['clientSeq'], 'client_saved_at' => Instant::toDb($it['clientSavedAt']), 'saved_at' => Instant::toDb($now),
            ];
            if (TenantDB::insertOrIgnore(self::ANSWERS, [...$row, 'attempt_id' => $a->id, 'exam_question_id' => $qid]) === 0) {
                TenantDB::table(self::ANSWERS)->where('attempt_id', $a->id)->where('exam_question_id', $qid)->where('client_seq', '<', $it['clientSeq'])->update($row);
            }
        }
        $ids = array_values(array_filter(array_unique(array_map(static fn (array $it): string => $it['examQuestionId'], $items)), static fn (string $id): bool => isset($known[$id])));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (TenantDB::table(self::ANSWERS)->where('attempt_id', $a->id)->whereIn('exam_question_id', $ids)->get(['exam_question_id', 'client_seq']) as $r) {
            $out[self::str($r->exam_question_id)] = (int) self::str($r->client_seq);
        }

        return $out;
    }

    /** Ends an attempt: marks every answer of the variant and publishes the result when nothing needs a teacher. */
    private function finalize(Attempt $a, Sitting $s, string $status, CarbonImmutable $at): void
    {
        $saved = $this->answers($a->id);
        $auto = BigDecimal::zero();
        $manual = 0;
        foreach ($this->keyOf($s, $a->variant_label) as $k) {
            $qid = self::str($k['examQuestionId'] ?? null);
            $r = $saved[$qid] ?? null;
            $m = AutoGrader::grade($k, $r['response'] ?? null);
            if ($m === null) {
                $manual++;
            } else {
                $auto = $auto->plus($m);
            }
            if ($r !== null) {
                TenantDB::table(self::ANSWERS)->where('attempt_id', $a->id)->where('exam_question_id', $qid)->update(['auto_marks' => $m, 'needs_manual' => $m === null]);
            }
        }
        $a->status = $status;
        $a->submitted_at = $at;
        $a->auto_score = (string) $auto;
        $a->pending_manual = $manual;
        $a->save();
        $this->audit->record($status === 'AUTO_SUBMITTED' ? 'exams.attempt.auto-submit' : 'exams.attempt.submit', 'Attempt', $a->id, after: ['autoScore' => (float) (string) $auto, 'pendingManual' => $manual]);
        $this->rescore($a, $s);
    }

    /** Recomputes the score from auto and teacher marks; publishes AttemptGraded once nothing is left to mark. */
    private function rescore(Attempt $a, Sitting $s): void
    {
        $key = $this->keyOf($s, $a->variant_label);
        $saved = $this->answers($a->id);
        $total = BigDecimal::zero();
        $pending = 0;
        foreach ($key as $k) {
            $r = $saved[self::str($k['examQuestionId'] ?? null)] ?? null;
            if ($r === null) {
                continue;
            }
            if ($r['manualMarks'] !== null) {
                $total = $total->plus($r['manualMarks']);
            } elseif ($r['needsManual']) {
                $pending++;
            } else {
                $total = $total->plus($r['autoMarks'] ?? '0');
            }
        }
        $a->pending_manual = $pending;
        if ($pending === 0) {
            $a->score = (string) $total->toScale(2, RoundingMode::HalfUp);
            $a->status = 'GRADED';
            $exam = Exam::query()->findOrFail($s->exam_id);
            $this->outbox->record(new AttemptGraded(
                $this->context->tenantId(), $a->id, $s->id, $s->assessment_id, $a->student_id, (string) $total, $a->max_score, $exam->id, $exam->subject_id,
                $this->gradedItems($a, $s, $exam, $key, $saved),
            ));
        }
        $a->save();
    }

    private function closeIfOverdue(Attempt $a, Sitting $s, CarbonImmutable $now): bool
    {
        if (! $now->gt($a->deadline_at->addSeconds($s->offline_grace_seconds))) {
            return false;
        }
        $this->finalize($a, $s, 'AUTO_SUBMITTED', $a->deadline_at);

        return true;
    }

    /** @param list<EventInput> $events */
    private function log(Attempt $a, array $events): void
    {
        if ($events === []) {
            return;
        }
        $now = Instant::toDb($this->access->now());
        foreach ($events as $ev) {
            TenantDB::insert('assessment_attempt_event', [
                'id' => (string) Str::uuid7(), 'attempt_id' => $a->id, 'kind' => $ev['kind'], 'at' => Instant::toDb($ev['at']),
                'detail' => $ev['detail'] === null ? null : mb_substr(self::json($ev['detail']), 0, 4000), 'received_at' => $now,
            ]);
        }
        $a->integrity_flags += count(array_filter($events, static fn (array $ev): bool => in_array($ev['kind'], self::FLAGGED, true)));
    }

    private static function checkDevice(Attempt $a, ?string $deviceId): void
    {
        $d = $deviceId === null ? null : (trim($deviceId) ?: null);
        if ($d !== null && $a->device_id !== null && $a->device_id !== $d && $a->status === 'IN_PROGRESS') {
            throw new ConflictProblem('session-superseded', 'The exam was opened on another device');
        }
    }

    /**
     * The variant a student sits: spread by a hash of the sitting seed and the student, so neighbours rarely share one
     * and the same student gets the same variant on a later attempt (Kotlin bit for bit). Variant A when the sitting turns
     * shuffling off.
     */
    private function variantFor(Sitting $s, Exam $e, string $student): string
    {
        $labels = array_values(ExamVariant::query()->where('exam_id', $e->id)->orderBy('label')->pluck('label')->all());
        if ($labels === []) {
            throw new DomainProblem('exam-not-approved', 'The exam has no frozen variants');
        }
        if (! $s->shuffle_questions && ! $s->shuffle_options) {
            return self::str($labels[0]);
        }

        return self::str($labels[(new SplitMix64(self::variantSeed($s->seed, $student)))->nextInt(count($labels))]);
    }

    /** Kotlin `seed xor uuid.mostSignificantBits xor (uuid.leastSignificantBits * 31)`, with 64-bit wrapping. */
    public static function variantSeed(int $seed, string $uuid): int
    {
        $hex = str_replace('-', '', strtolower($uuid));
        /** @var array{1: int} $msb */
        $msb = unpack('J', (string) hex2bin(substr($hex, 0, 16)));
        /** @var array{1: int} $lsb */
        $lsb = unpack('J', (string) hex2bin(substr($hex, 16, 16)));

        return $seed ^ $msb[1] ^ SplitMix64::mul($lsb[1], 31);
    }

    /**
     * Each question's marks and choices with where it sits in the syllabus, for AttemptGraded.
     *
     * @param  list<array<string, mixed>>  $key
     * @param  array<string, Saved>  $saved
     * @return list<array{examQuestionId: string, questionId: string, unitId: string|null, lessonId: string|null, objectiveId: string|null, earned: float, possible: float, answered: bool, chosen: list<int>}>
     */
    private function gradedItems(Attempt $a, Sitting $s, Exam $exam, array $key, array $saved): array
    {
        $content = $this->exams->content($exam);
        $questionOf = [];
        foreach ($content['questions'] as $q) {
            $questionOf[$q->id] = $content['versions'][$q->question_version_id]->question_id ?? null;
        }
        $ids = array_values(array_unique(array_filter($questionOf, is_string(...))));
        $syllabus = $ids === [] ? [] : Question::query()->withTrashed()->whereIn('id', $ids)->get(['id', 'unit_id', 'lesson_id', 'objective_id'])->keyBy('id')->all();
        $printed = [];
        foreach ($this->variant($s, $a->variant_label)->question_order ?? [] as $vq) {
            $printed[self::str($vq['examQuestionId'] ?? null)] = is_array($vq['options'] ?? null) ? array_values($vq['options']) : [];
        }
        $out = [];
        foreach ($key as $k) {
            $eqId = self::str($k['examQuestionId'] ?? null);
            $questionId = $questionOf[$eqId] ?? null;
            if ($questionId === null) {
                continue;
            }
            $r = $saved[$eqId] ?? null;
            $earned = $r['manualMarks'] ?? $r['autoMarks'] ?? '0';
            $options = $printed[$eqId] ?? [];
            $chosen = [];
            if ($r !== null && is_array($r['response']['keys'] ?? null)) {
                foreach ($r['response']['keys'] as $p) {
                    $n = is_int($p) ? $p : (is_string($p) && preg_match('/^[+-]?\d+$/', $p) === 1 ? (int) $p : null);
                    if ($n !== null) {
                        $chosen[] = isset($options[$n]) && is_int($options[$n]) ? $options[$n] : $n;
                    }
                }
            }
            sort($chosen);
            $q = $syllabus[$questionId] ?? null;
            $out[] = [
                'examQuestionId' => $eqId, 'questionId' => $questionId, 'unitId' => $q?->unit_id, 'lessonId' => $q?->lesson_id, 'objectiveId' => $q?->objective_id,
                'earned' => (float) $earned, 'possible' => (float) self::decimal($k['marks'] ?? 0), 'answered' => $r !== null && $r['response'] !== [], 'chosen' => $chosen,
            ];
        }

        return $out;
    }

    private function variant(Sitting $s, string $label): ?ExamVariant
    {
        return ExamVariant::query()->where('exam_id', $s->exam_id)->where('label', $label)->first();
    }

    /** @return list<array<string, mixed>> */
    private function keyOf(Sitting $s, string $label): array
    {
        $v = $this->variant($s, $label) ?? throw new DomainProblem('exam-not-approved', "The exam's variants are missing");

        return $v->answer_key;
    }

    /** @return array<string, mixed> */
    private function paper(Attempt $a, Sitting $s): array
    {
        $e = Exam::query()->findOrFail($s->exam_id);
        $content = $this->exams->content($e);
        $variant = $this->variant($s, $a->variant_label) ?? throw new DomainProblem('exam-not-approved', "The exam's variants are missing");
        $eqs = [];
        foreach ($content['questions'] as $q) {
            $eqs[$q->id] = $q;
        }
        $saved = $this->answers($a->id);
        $now = $this->access->now();
        $showMarks = $a->status === 'GRADED' && $s->show_results_at !== null && ! $now->lt($s->show_results_at);
        $bySection = [];
        foreach ($variant->question_order as $vq) {
            $eq = $eqs[self::str($vq['examQuestionId'] ?? null)] ?? null;
            if ($eq !== null) {
                $bySection[$eq->section_id][] = $vq;
            }
        }
        $sections = [];
        foreach ($content['sections'] as $sec) {
            $qs = $bySection[$sec->id] ?? null;
            if ($qs === null) {
                continue;
            }
            usort($qs, static fn (array $x, array $y): int => self::int($x['number'] ?? 0) <=> self::int($y['number'] ?? 0));
            $sections[] = ['title' => $sec->title, 'instructions' => $sec->instructions, 'questions' => array_map(function (array $vq) use ($eqs, $content, $saved, $showMarks): array {
                $eq = $eqs[self::str($vq['examQuestionId'])];
                $v = $content['versions'][$eq->question_version_id];
                $spec = $v->answer_spec ?? [];
                $r = $saved[$eq->id] ?? null;
                $order = array_map(self::int(...), is_array($vq['options'] ?? null) ? array_values($vq['options']) : []);
                $items = array_map(self::int(...), is_array($vq['items'] ?? null) ? array_values($vq['items']) : []);
                $options = [];
                $right = [];
                $blanks = null;
                switch ($v->type) {
                    case 'SINGLE_CHOICE':
                    case 'MULTIPLE_CHOICE':
                        foreach ($order as $printed => $original) {
                            $options[] = ['key' => (string) $printed, 'body' => $v->options[$original]['body'] ?? []];
                        }
                        break;
                    case 'MATCHING':
                        $pairs = array_values(array_filter(is_array($spec['pairs'] ?? null) ? $spec['pairs'] : [], is_array(...)));
                        foreach ($pairs as $i => $p) {
                            $options[] = ['key' => (string) $i, 'body' => ImportText::doc(self::str($p['left'] ?? null))];
                        }
                        $right = array_map(static fn (int $i): string => self::str($pairs[$i]['right'] ?? null), $items);
                        break;
                    case 'ORDERING':
                        $list = is_array($spec['items'] ?? null) ? array_values($spec['items']) : [];
                        foreach ($items as $printed => $original) {
                            $options[] = ['key' => (string) $printed, 'body' => ImportText::doc(self::str($list[$original] ?? null))];
                        }
                        break;
                    case 'FILL_BLANK':
                        $blanks = is_array($spec['blanks'] ?? null) ? count($spec['blanks']) : null;
                        break;
                }

                return [
                    'examQuestionId' => $eq->id, 'number' => self::int($vq['number'] ?? 0), 'type' => $v->type, 'marks' => (float) $eq->marks, 'stem' => $v->stem,
                    'options' => $options, 'matchingRight' => $right, 'blanks' => $blanks,
                    'savedResponse' => $r === null ? null : (object) $r['response'], 'savedSeq' => $r['clientSeq'] ?? null,
                    'awarded' => $showMarks ? (float) ($r === null ? 0 : ($r['manualMarks'] ?? $r['autoMarks'] ?? 0)) : null,
                    'feedback' => $showMarks ? ($r['feedback'] ?? null) : null,
                ];
            }, $qs)];
        }

        return [
            'attemptId' => $a->id, 'sittingId' => $s->id, 'title' => $s->title, 'status' => $a->status, 'variantLabel' => $a->variant_label,
            'startedAt' => Instant::toJson($a->started_at), 'deadlineAt' => Instant::toJson($a->deadline_at), 'serverTime' => Instant::toJson($now),
            'offlineGraceSeconds' => $s->offline_grace_seconds, 'sections' => $sections, 'score' => $showMarks && $a->score !== null ? (float) $a->score : null,
            'maxScore' => (float) $a->max_score,
        ];
    }

    /** @return array<string, Saved> */
    private function answers(string $attemptId): array
    {
        $out = [];
        foreach (TenantDB::table(self::ANSWERS)->where('attempt_id', $attemptId)->get() as $r) {
            $response = json_decode(self::str($r->response), true);
            $out[self::str($r->exam_question_id)] = [
                'response' => is_array($response) ? $response : [], 'clientSeq' => (int) self::str($r->client_seq),
                'autoMarks' => $r->auto_marks === null ? null : self::str($r->auto_marks), 'needsManual' => (bool) $r->needs_manual,
                'manualMarks' => $r->manual_marks === null ? null : self::str($r->manual_marks), 'feedback' => $r->feedback === null ? null : self::str($r->feedback),
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $attemptIds
     * @return array<string, int>
     */
    private function answeredCounts(array $attemptIds): array
    {
        if ($attemptIds === []) {
            return [];
        }
        $out = [];
        foreach (TenantDB::table(self::ANSWERS)->whereIn('attempt_id', $attemptIds)->whereRaw('json_length(response) > 0')
            ->groupBy('attempt_id')->selectRaw('attempt_id, count(*) as n')->get() as $r) {
            $out[self::str($r->attempt_id)] = (int) self::str($r->n);
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function essayItems(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $sittings = Sitting::query()->whereIn('id', array_values(array_unique(array_map(static fn (array $r): string => self::str($r['sitting_id']), $rows))))->get()->keyBy('id')->all();
        $keys = [];
        $contents = [];

        return array_map(function (array $r) use ($sittings, &$keys, &$contents): array {
            $s = $sittings[self::str($r['sitting_id'])];
            $label = self::str($r['variant_label']);
            if (! isset($keys[$s->id][$label])) {
                foreach ($this->keyOf($s, $label) as $k) {
                    $keys[$s->id][$label][self::str($k['examQuestionId'] ?? null)] = $k;
                }
            }
            $contents[$s->exam_id] ??= $this->exams->content(Exam::query()->findOrFail($s->exam_id));
            $content = $contents[$s->exam_id];
            $qid = self::str($r['exam_question_id']);
            $eq = array_values(array_filter($content['questions'], static fn (ExamQuestion $q): bool => $q->id === $qid))[0];
            $v = $content['versions'][$eq->question_version_id];
            $k = $keys[$s->id][$label][$qid] ?? [];
            $attemptId = self::str($r['attempt_id']);
            $response = json_decode(self::str($r['response']), true);

            return [
                'attemptId' => $attemptId, 'examQuestionId' => $qid, 'sittingId' => $s->id, 'number' => self::int($k['number'] ?? 0),
                'anonymizedStudentLabel' => self::anonymous($attemptId), 'stem' => $v->stem, 'response' => is_array($response) ? (object) $response : new \stdClass,
                'rubric' => $v->rubric, 'maxMarks' => (float) self::decimal($k['marks'] ?? 0), 'marks' => $r['manual_marks'] === null ? null : (float) self::str($r['manual_marks']),
            ];
        }, $rows);
    }

    /** A stable label that hides who wrote the answer (blind marking). */
    public static function anonymous(string $attemptId): string
    {
        return '#'.strtoupper(substr(hash('sha256', $attemptId), 0, 6));
    }

    /** @return array<string, mixed> */
    private function row(Attempt $a, int $total): array
    {
        return self::statusRow($a->id, $a->student_id, null, $a->status, $this->answeredCounts([$a->id])[$a->id] ?? 0, $total, $a->integrity_flags, $a->last_seen_at, $a->score, $a->max_score, $a->variant_label);
    }

    /**
     * @param  array<string, string|null>|null  $name
     * @return array{attemptId: string|null, studentId: string, studentName: array<string, string|null>|null, status: string, answered: int, total: int, integrityFlags: int, lastSeenAt: string|null, score: float|null, maxScore: float|null, variantLabel: string|null}
     */
    private static function statusRow(?string $attemptId, string $studentId, ?array $name, string $status, int $answered, int $total, int $flags, ?CarbonImmutable $lastSeen, ?string $score, ?string $max, ?string $variant): array
    {
        return [
            'attemptId' => $attemptId, 'studentId' => $studentId, 'studentName' => $name, 'status' => $status, 'answered' => $answered, 'total' => $total, 'integrityFlags' => $flags,
            'lastSeenAt' => $lastSeen === null ? null : Instant::toJson($lastSeen), 'score' => $score === null ? null : (float) $score,
            'maxScore' => $max === null ? null : (float) $max, 'variantLabel' => $variant,
        ];
    }

    private function totalQuestions(Sitting $s): int
    {
        $first = ExamVariant::query()->where('exam_id', $s->exam_id)->orderBy('label')->first();

        return $first === null ? 0 : count($first->question_order);
    }

    /** @return list<string> */
    private function roster(Sitting $s): array
    {
        $day = $s->window_start->setTimezone($this->access->zone())->startOfDay();

        return array_values(array_unique(array_merge([], ...array_values($this->people->rosters($s->class_ids, $day)))));
    }

    /**
     * @param  list<string>  $classIds
     * @return list<string>
     */
    private function checkClasses(Exam $e, array $classIds): array
    {
        if ($classIds === []) {
            throw new DomainProblem('classes-required', 'Choose at least one class');
        }
        $infos = $this->academic->classes($classIds);
        foreach ($classIds as $id) {
            $c = $infos[$id] ?? throw new NotFoundProblem('Class', $id);
            if ($c->gradeNodeId !== $e->grade_node_id) {
                throw new DomainProblem('class-not-in-grade', "A class is not in the exam's grade", ['classId' => $id]);
            }
        }

        return array_values(array_unique($classIds));
    }

    /** @return list<string> */
    private function visibleSittingIds(): array
    {
        $rows = Sitting::query()->whereExists(static fn ($q) => $q->from('assessment_attempt as a')->whereColumn('a.sitting_id', 'assessment_sitting.id')
            ->whereColumn('a.tenant_id', 'assessment_sitting.tenant_id')->where('a.pending_manual', '>', 0)->whereNull('a.deleted_at'))->get(['id', 'exam_id'])->all();
        $out = [];
        foreach ($rows as $s) {
            try {
                $this->exams->loadVisible($s->exam_id);
                $out[] = $s->id;
            } catch (NotFoundProblem) {
                // not the caller's exam
            }
        }

        return $out;
    }

    private function loadSittingForStaff(string $id): Sitting
    {
        $s = Sitting::query()->find($id) ?? throw new NotFoundProblem('Sitting', $id);
        $this->exams->loadVisible($s->exam_id);

        return $s;
    }

    private function loadOwnAttempt(string $id, bool $lock = false): Attempt
    {
        $student = $this->callerStudent();
        $q = Attempt::query();
        if ($lock) {
            $q->lockForUpdate();
        }
        $a = $q->find($id) ?? throw new NotFoundProblem('Attempt', $id);
        if ($a->student_id !== $student) {
            throw new NotFoundProblem('Attempt', $id);
        }

        return $a;
    }

    /** Only students sit online exams (parents see results, they do not answer for their children). */
    private function callerStudent(): string
    {
        $s = $this->access->scope();
        if ($s->kind !== AccessScope::SELF || $s->personId === null) {
            throw new DomainProblem('student-only', 'Only a student can take an online exam');
        }

        return $s->personId;
    }

    /** @return array<string, mixed> */
    private function dto(Sitting $s, Exam $e): array
    {
        return [
            'id' => $s->id, 'examId' => $s->exam_id, 'assessmentId' => $s->assessment_id, 'title' => $s->title, 'classIds' => $s->class_ids,
            'windowStart' => Instant::toJson($s->window_start), 'windowEnd' => Instant::toJson($s->window_end), 'durationMinutes' => $s->duration_min,
            'shuffleQuestions' => $s->shuffle_questions, 'shuffleOptions' => $s->shuffle_options, 'maxAttempts' => $s->max_attempts,
            'offlineGraceSeconds' => $s->offline_grace_seconds, 'showResultsAt' => $s->show_results_at === null ? null : Instant::toJson($s->show_results_at),
            'myAttemptStatus' => null, 'myAttemptId' => null, 'subjectId' => $e->subject_id,
        ];
    }

    /** @param array<string, string|null>|null $name */
    private static function nameAr(?array $name): string
    {
        return $name['ar'] ?? '';
    }

    private static function clamp(int $v, int $min, int $max): int
    {
        return max($min, min($max, $v));
    }

    private static function json(mixed $v): string
    {
        return json_encode($v === [] ? new \stdClass : $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    public static function decimal(mixed $v): string
    {
        return match (true) {
            is_float($v) => sprintf('%.10F', $v),
            is_int($v), is_string($v) && is_numeric($v) => (string) $v,
            default => '0',
        };
    }

    private static function int(mixed $v): int
    {
        return is_int($v) ? $v : (is_numeric($v) ? (int) $v : 0);
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : (is_scalar($v) ? (string) $v : '');
    }
}
