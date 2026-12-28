<?php

declare(strict_types=1);

namespace App\Modules\Grading\Appeals;

use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\FinanceApi;
use App\Modules\Grading\Marks\MarkService;
use App\Modules\Grading\Models\Appeal;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\Mark;
use App\Modules\Grading\Support\GradingAccess;
use App\Modules\Grading\Support\Num;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Binding;
use App\Platform\Http\Pagination\CursorPage;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Appeals (M18, Kotlin `AppealService`). A student or parent appeals a released, published mark within the window
 * (R18.1); a fee raises an invoice and the appeal waits for payment. A reviewer starts the review and names re-markers,
 * who must not include the original teacher (R18.2); a re-marker submits a mark; someone other than the re-marker
 * decides. Accepting amends the mark through the audited amendment path, which recomputes results and reissues report
 * cards (R18.3). The student's guardians and the student are notified at every step.
 *
 * @phpstan-type AppealTransition array{action: string, remarkerIds: list<string>, remarkValue: BigDecimal|null, decision: string|null, reason: string|null}
 * @phpstan-type Settings array{appealWindowDays: int, appealFeeMinor: int, currency: string}
 */
final readonly class AppealService
{
    public const array STATUSES = ['SUBMITTED', 'AWAITING_PAYMENT', 'UNDER_REVIEW', 'REMARKED', 'ACCEPTED', 'REJECTED', 'WITHDRAWN'];

    public const array ACTIONS = ['START_REVIEW', 'ASSIGN_REMARKER', 'SUBMIT_REMARK', 'DECIDE', 'WITHDRAW'];

    private const array STATUS_AR = [
        'SUBMITTED' => 'مقدَّم', 'AWAITING_PAYMENT' => 'بانتظار سداد الرسوم', 'UNDER_REVIEW' => 'قيد المراجعة', 'REMARKED' => 'أعيد التصحيح',
        'ACCEPTED' => 'مقبول', 'REJECTED' => 'مرفوض', 'WITHDRAWN' => 'مسحوب',
    ];

    public function __construct(
        private MarkService $marks,
        private GradingAccess $access,
        private CurriculumApi $curriculum,
        private PeopleApi $people,
        private FinanceApi $finance,
        private NotificationApi $notifications,
        private AuditTrail $audit,
    ) {}

    /** @return array<string, mixed> */
    public function file(?string $markId, string $reason, ?string $assessmentId, ?string $studentId): array
    {
        return TenantDB::transaction(function () use ($markId, $reason, $assessmentId, $studentId): array {
            $learners = $this->access->learnerStudents() ?? throw new DomainProblem('learner-only', 'Only a student or their parent can appeal a mark');
            $found = match (true) {
                $markId !== null => Mark::query()->find($markId),
                $assessmentId !== null && $studentId !== null => Mark::query()->where('assessment_id', $assessmentId)->where('student_id', $studentId)->first(),
                default => throw new DomainProblem('mark-required', 'Name the mark, or the assessment and the student'),
            };
            $missing = $markId ?? (string) $assessmentId;
            if ($found === null || ! in_array($found->student_id, $learners, true)) {
                throw new NotFoundProblem('Mark', $missing);
            }
            $m = $found;
            $a = GradedAssessment::query()->findOrFail($m->assessment_id);
            $today = $this->access->today();
            $release = $a->release_on;
            if (! $m->published || $release === null || $release->gt($today)) {
                throw new NotFoundProblem('Mark', $missing);
            }
            $reason = trim($reason);
            $length = mb_strlen($reason);
            if ($length < 10 || $length > 2000) {
                throw new DomainProblem('invalid-reason', 'Explain the appeal in 10 to 2000 characters');
            }
            $s = $this->settings();
            $closes = $release->addDays($s['appealWindowDays']);
            if ($today->gt($closes)) {
                throw new DomainProblem('appeal-window-closed', 'Appeals for this mark closed on '.$closes->toDateString(), ['closedOn' => $closes->toDateString()]);
            }
            if (Appeal::query()->where('mark_id', $m->id)->where('status', '<>', 'WITHDRAWN')->exists()) {
                throw new ConflictProblem('appeal-exists', 'This mark already has an appeal');
            }
            $ap = new Appeal([
                'mark_id' => $m->id, 'assessment_id' => $a->id, 'student_id' => $m->student_id, 'original_value' => $m->value, 'reason' => $reason,
                'fee_minor' => $s['appealFeeMinor'], 'currency' => $s['currency'], 'filed_by' => $this->access->userId(), 'status' => 'SUBMITTED', 'remarker_ids' => [], 'history' => [],
            ]);
            $ap->save();
            if ($s['appealFeeMinor'] > 0) {
                $title = Binding::show($a->title) ?? ['ar' => '', 'en' => null];
                $ap->invoice_id = $this->finance->charge(new ChargeRequest(
                    $m->student_id, 'APPEAL', ['ar' => 'رسوم تظلّم: '.$title['ar'], 'en' => 'Appeal fee: '.($title['en'] ?? $title['ar'])], $s['appealFeeMinor'], $s['currency'],
                    $today->addDays(3), "grading-appeal:{$ap->id}",
                ));
                $this->move($ap, 'AWAITING_PAYMENT', 'invoice issued');
            } else {
                $this->move($ap, 'SUBMITTED', null);
            }
            $ap->save();
            $this->audit->record('grading.appeal.file', 'Appeal', $ap->id, after: ['markId' => $m->id, 'fee' => $s['appealFeeMinor'], 'status' => $ap->status]);
            $this->notify($ap, $a);

            return self::dto($ap, $a, $m);
        });
    }

    /**
     * @param  AppealTransition  $t
     * @return array<string, mixed>
     */
    public function transition(string $id, array $t): array
    {
        return TenantDB::transaction(function () use ($id, $t): array {
            $ap = Appeal::query()->lockForUpdate()->find($id) ?? throw new NotFoundProblem('Appeal', $id);
            $a = GradedAssessment::query()->findOrFail($ap->assessment_id);
            $m = Mark::query()->findOrFail($ap->mark_id);
            $me = $this->access->userId();
            $staff = $this->access->staffId();
            switch ($t['action']) {
                case 'WITHDRAW':
                    if ($ap->filed_by !== $me && ! in_array($ap->student_id, $this->access->learnerStudents() ?? [], true)) {
                        throw new NotFoundProblem('Appeal', $id);
                    }
                    if (! in_array($ap->status, ['SUBMITTED', 'AWAITING_PAYMENT', 'UNDER_REVIEW'], true)) {
                        throw self::invalid($ap);
                    }
                    $this->move($ap, 'WITHDRAWN', $t['reason']);
                    break;
                case 'SUBMIT_REMARK':
                    if ($staff === null || ! in_array($staff, $ap->remarker_ids, true)) {
                        throw new NotFoundProblem('Appeal', $id);
                    }
                    if ($ap->status !== 'UNDER_REVIEW') {
                        throw self::invalid($ap);
                    }
                    $v = $t['remarkValue'] ?? throw new DomainProblem('remark-required', 'Give the re-marked value');
                    if ($v->isNegative() || $v->isGreaterThan($a->max_marks)) {
                        throw new DomainProblem('out-of-range', "The value is between 0 and {$a->max_marks}", ['max' => (float) $a->max_marks]);
                    }
                    $ap->remark_value = (string) $v->toScale(2, RoundingMode::HalfUp);
                    $ap->remarked_by = $me;
                    $this->move($ap, 'REMARKED', $t['reason']);
                    break;
                default:
                    if (! Authz::has('grading:appeal:process') || $this->access->learnerStudents() !== null || ! $this->access->seesAssessment($a)) {
                        throw new NotFoundProblem('Appeal', $id);
                    }
                    $this->review($ap, $a, $m, $t, $me);
            }
            $ap->save();
            $this->audit->record('grading.appeal.'.str_replace('_', '-', strtolower($t['action'])), 'Appeal', $ap->id, after: [
                'status' => $ap->status, 'remarkerIds' => $ap->remarker_ids, 'remarkValue' => Num::json($ap->remark_value), 'reason' => $t['reason'],
            ]);
            $this->notify($ap, $a);

            return self::dto($ap, $a, Mark::query()->findOrFail($ap->mark_id));
        });
    }

    /** Moves appeals out of AWAITING_PAYMENT once their invoice is paid. */
    public function invoicePaid(string $invoiceId): void
    {
        foreach (Appeal::query()->where('invoice_id', $invoiceId)->where('status', 'AWAITING_PAYMENT')->lockForUpdate()->get() as $ap) {
            $this->move($ap, 'SUBMITTED', 'fee paid');
            $ap->save();
            $this->audit->record('grading.appeal.paid', 'Appeal', $ap->id, after: ['invoiceId' => $invoiceId]);
            $this->notify($ap, GradedAssessment::query()->findOrFail($ap->assessment_id));
        }
    }

    /** @return CursorPage<array<string, mixed>> */
    public function list(?string $status, ?string $cursor, ?int $limit): CursorPage
    {
        return TenantDB::transaction(function () use ($status, $cursor, $limit): CursorPage {
            $size = max(1, min(200, $limit ?? 50));
            $learners = $this->access->learnerStudents();
            if ($learners === []) {
                return new CursorPage([], null);
            }
            $list = Appeal::query()
                ->when($status !== null, static fn ($q) => $q->where('status', $status))
                ->when($cursor !== null, static fn ($q) => $q->where('id', '>', $cursor))
                ->when($learners !== null, static fn ($q) => $q->whereIn('student_id', (array) $learners))
                ->orderBy('id')->limit($size * 4 + 1)->get();
            $byAssessment = GradedAssessment::query()->whereIn('id', $list->pluck('assessment_id')->unique()->all())->get()->keyBy('id');
            $staff = $this->access->staffId();
            $visible = $list->filter(fn (Appeal $ap): bool => $learners !== null || ($staff !== null && in_array($staff, $ap->remarker_ids, true))
                || (($x = $byAssessment->get($ap->assessment_id)) !== null && $this->access->seesAssessment($x)))->values();
            $page = $visible->take($size);
            $marks = Mark::query()->whereIn('id', $page->pluck('mark_id')->all())->get()->keyBy('id');
            $items = $page->map(static fn (Appeal $ap): array => self::dto($ap, $byAssessment->get($ap->assessment_id) ?? GradedAssessment::query()->findOrFail($ap->assessment_id),
                $marks->get($ap->mark_id) ?? Mark::query()->findOrFail($ap->mark_id)))->values()->all();
            $items = array_values($items);
            $more = $visible->count() > $size || $list->count() > $size * 4;

            return new CursorPage($items, $more ? $page->last()?->id : null);
        });
    }

    /** @return Settings */
    public function settings(): array
    {
        $r = TenantDB::table('grading_setting')->first(['appeal_window_days', 'appeal_fee_minor', 'currency']);

        return $r === null ? ['appealWindowDays' => 7, 'appealFeeMinor' => 0, 'currency' => 'EGP']
            : ['appealWindowDays' => (int) $r->appeal_window_days, 'appealFeeMinor' => (int) $r->appeal_fee_minor, 'currency' => (string) $r->currency];
    }

    /**
     * @param  Settings  $s
     * @return Settings
     */
    public function saveSettings(array $s): array
    {
        return TenantDB::transaction(function () use ($s): array {
            if ($s['appealWindowDays'] < 1 || $s['appealWindowDays'] > 90) {
                throw new DomainProblem('invalid-window', 'The appeal window is 1 to 90 days');
            }
            if ($s['appealFeeMinor'] < 0) {
                throw new DomainProblem('invalid-fee', 'The fee cannot be negative');
            }
            if (preg_match('/^[A-Z]{3}$/', $s['currency']) !== 1) {
                throw new DomainProblem('invalid-currency', 'Use a 3-letter currency code');
            }
            TenantDB::upsert('grading_setting', [[
                'appeal_window_days' => $s['appealWindowDays'], 'appeal_fee_minor' => $s['appealFeeMinor'], 'currency' => $s['currency'],
                'updated_at' => Instant::toDb($this->access->now()), 'updated_by' => $this->access->userId(),
            ]], ['tenant_id'], ['appeal_window_days', 'appeal_fee_minor', 'currency', 'updated_at', 'updated_by']);
            $this->audit->record('grading.settings.update', 'GradingSettings', null, after: ['appealWindowDays' => $s['appealWindowDays'], 'appealFeeMinor' => $s['appealFeeMinor']]);

            return $this->settings();
        });
    }

    // ─────────────── internals ───────────────

    /** @param AppealTransition $t */
    private function review(Appeal $ap, GradedAssessment $a, Mark $m, array $t, string $me): void
    {
        switch ($t['action']) {
            case 'START_REVIEW':
                if ($ap->status !== 'SUBMITTED') {
                    throw self::invalid($ap);
                }
                $this->move($ap, 'UNDER_REVIEW', $t['reason']);
                break;
            case 'ASSIGN_REMARKER':
                if ($ap->status !== 'UNDER_REVIEW') {
                    throw self::invalid($ap);
                }
                if ($t['remarkerIds'] === []) {
                    throw new DomainProblem('remarker-required', 'Name at least one re-marker');
                }
                $known = $this->people->staff($t['remarkerIds']);
                foreach ($t['remarkerIds'] as $sid) {
                    if (! isset($known[$sid])) {
                        throw new NotFoundProblem('Staff', $sid);
                    }
                }
                $graders = $this->originalGraders($a, $m);
                if (array_intersect($t['remarkerIds'], $graders) !== []) {
                    throw new DomainProblem('remarker-is-grader', 'The re-marker must not be the teacher who marked it');
                }
                $ap->remarker_ids = array_values(array_unique($t['remarkerIds']));
                $this->record($ap, $ap->status, $ap->status, 'remarkers: '.count($ap->remarker_ids));
                break;
            case 'DECIDE':
                if ($ap->status !== 'REMARKED') {
                    throw self::invalid($ap);
                }
                if ($ap->remarked_by === $me) {
                    throw new DomainProblem('four-eyes', 'Someone other than the re-marker decides');
                }
                $reason = trim($t['reason'] ?? '');
                if (mb_strlen($reason) < 5) {
                    throw new DomainProblem('reason-required', 'Give the reason for the decision');
                }
                if (! in_array($t['decision'], ['ACCEPTED', 'REJECTED'], true)) {
                    throw new DomainProblem('decision-required', 'Decide ACCEPTED or REJECTED');
                }
                $ap->decision_reason = $reason;
                $ap->decided_by = $me;
                $this->move($ap, $t['decision'], $reason);
                $ap->save();
                $remark = BigDecimal::of((string) $ap->remark_value);
                if ($t['decision'] === 'ACCEPTED' && ($m->value === null || ! $remark->isEqualTo($m->value))) {
                    $this->marks->amendForAppeal($m->id, $remark, "Appeal accepted: {$reason}", $ap->id);
                }
                break;
        }
    }

    /**
     * The staff who marked: the assignment's teacher and whoever entered or last changed the mark.
     *
     * @return list<string>
     */
    private function originalGraders(GradedAssessment $a, Mark $m): array
    {
        $out = [];
        $teacher = $this->curriculum->assignment($a->teaching_assignment_id)?->teacherId;
        if ($teacher !== null) {
            $out[] = $teacher;
        }
        foreach (array_unique(array_filter([$m->created_by, $m->updated_by])) as $user) {
            $sid = $this->people->staffByUser((string) $user)?->id;
            if ($sid !== null) {
                $out[] = $sid;
            }
        }

        return array_values(array_unique($out));
    }

    private function move(Appeal $ap, string $to, ?string $note): void
    {
        $from = $ap->status;
        $ap->status = $to;
        $this->record($ap, $from, $to, $note);
    }

    private function record(Appeal $ap, string $from, string $to, ?string $note): void
    {
        $ap->history = [...$ap->history, ['from' => $from, 'to' => $to, 'actorId' => $this->access->userId(), 'note' => $note, 'at' => Instant::toJson($this->access->now())]];
    }

    private static function invalid(Appeal $ap): ConflictProblem
    {
        return new ConflictProblem('invalid-transition', 'The appeal is '.strtolower($ap->status));
    }

    private function notify(Appeal $ap, GradedAssessment $a): void
    {
        $users = $this->people->guardianUsers([$ap->student_id])[$ap->student_id] ?? [];
        $self = $this->people->studentUsers([$ap->student_id])[$ap->student_id] ?? null;
        if ($self !== null) {
            $users[] = $self;
        }
        $student = $this->people->studentSummaries([$ap->student_id])[0] ?? null;
        if ($users === [] || $student === null) {
            return;
        }
        $this->notifications->notify(new NotificationRequest(
            array_values(array_unique($users)), 'grading.appeal-updated', NotificationCategory::Appeals,
            ['student.name' => (string) ($student->fullName['ar'] ?? ''), 'assessment.title' => Binding::show($a->title)['ar'] ?? '', 'status' => self::STATUS_AR[$ap->status]],
            dedupKey: "appeal:{$ap->id}:{$ap->status}:".count($ap->history), deepLink: "taallam://appeals/{$ap->id}",
            payload: ['appealId' => $ap->id, 'status' => $ap->status],
        ));
    }

    /** @return array<string, mixed> */
    private static function dto(Appeal $ap, GradedAssessment $a, Mark $m): array
    {
        return [
            'id' => $ap->id, 'markId' => $ap->mark_id, 'studentId' => $ap->student_id, 'assessmentId' => $ap->assessment_id, 'assessmentTitle' => Binding::show($a->title),
            'maxMarks' => (float) $a->max_marks, 'originalValue' => Num::json($ap->original_value), 'currentValue' => Num::json($m->value), 'reason' => $ap->reason,
            'fee' => $ap->fee_minor > 0 ? ['amountMinor' => $ap->fee_minor, 'currency' => $ap->currency] : null, 'invoiceId' => $ap->invoice_id, 'status' => $ap->status,
            'remarkerIds' => $ap->remarker_ids, 'remarkValue' => Num::json($ap->remark_value), 'decisionReason' => $ap->decision_reason, 'history' => $ap->history,
            'createdAt' => $ap->created_at === null ? null : Instant::toJson($ap->created_at),
        ];
    }
}
