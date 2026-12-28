<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Projections;

use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Platform\Outbox\OutboxMessage;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Expression;

/**
 * Projects domain events into the read models (ADR-0020, Kotlin `AnalyticsProjector`). Every handler is an idempotent
 * upsert keyed by the source's own ids, so the live stream and a replay of the outbox (rebuild) give the same tables.
 * Returns the students whose data changed, for the early-warning rules. Runs in the event's tenant.
 */
final readonly class AnalyticsProjector
{
    public const array EVENTS = [
        'grading.grades-published', 'grading.grade-amended', 'attendance.recorded', 'homework.assigned', 'homework.submitted', 'homework.graded',
        'assessment.attempt-graded', 'finance.payment-posted', 'finance.payment-reversed', 'content.published', 'content.viewed', 'identity.student-active',
    ];

    public const array FACT_TABLES = [
        'analytics_assessment_fact', 'analytics_mark_fact', 'analytics_attendance_fact', 'analytics_homework_fact', 'analytics_item_fact', 'analytics_payment_fact',
        'analytics_payment_reversal_fact', 'analytics_content_fact', 'analytics_content_view_fact', 'analytics_app_usage_fact',
    ];

    public function __construct(private CurriculumApi $curriculum, private PeopleApi $people, private AnalyticsCalendar $calendar) {}

    /**
     * Applies one event inside the tenant's transaction.
     *
     * @return list<string> students whose facts changed
     */
    public function apply(OutboxMessage $m): array
    {
        $p = $m->data();
        $at = CarbonImmutable::instance(Instant::fromDb($m->occurredAt));

        return match ($m->eventType) {
            'grading.grades-published' => $this->gradesPublished($p),
            'grading.grade-amended' => $this->gradeAmended($p),
            'attendance.recorded' => $this->attendance($p),
            'homework.assigned' => $this->homeworkAssigned($p),
            'homework.submitted' => $this->homeworkSubmitted($p),
            'homework.graded' => $this->homeworkGraded($p),
            'assessment.attempt-graded' => $this->attemptGraded($p, $at),
            'content.published' => $this->contentPublished($p),
            'content.viewed' => $this->contentViewed($p),
            'identity.student-active' => $this->studentActive($p),
            'finance.payment-posted' => $this->paymentPosted($p, $at),
            'finance.payment-reversed' => $this->paymentReversed($p, $at),
            default => [],
        };
    }

    /** @param array<string, mixed> $p */
    private static function text(array $p, string $field): ?string
    {
        $v = $p[$field] ?? null;

        return is_scalar($v) && $v !== '' ? (string) $v : null;
    }

    /**
     * Decimals travel as JSON numbers here and as strings in events written by the Kotlin backend.
     *
     * @param  array<string, mixed>  $p
     */
    private static function decimal(array $p, string $field): ?string
    {
        $v = $p[$field] ?? null;

        return is_int($v) || is_float($v) || (is_string($v) && is_numeric($v)) ? number_format((float) $v, 2, '.', '') : null;
    }

    /** @param array<string, mixed> $p */
    private static function date(array $p, string $field): ?string
    {
        $v = self::text($p, $field);

        return $v === null ? null : substr($v, 0, 10);
    }

    /** @param array<string, mixed> $p */
    private static function instant(array $p, string $field): ?string
    {
        $v = self::text($p, $field);

        return $v === null ? null : Instant::toDb(CarbonImmutable::parse($v)->utc());
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<mixed>
     */
    private static function list(array $p, string $field): array
    {
        $v = $p[$field] ?? null;

        return is_array($v) ? array_values($v) : [];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function gradesPublished(array $p): array
    {
        $max = self::decimal($p, 'maxMarks');
        if ($max === null) {
            return []; // published before marks travelled with the event
        }
        $id = (string) self::text($p, 'assessmentId');
        $subject = (string) self::text($p, 'subjectId');
        $group = (string) self::text($p, 'groupId');
        $year = self::text($p, 'academicYearId');
        $assignment = self::text($p, 'teachingAssignmentId');
        $teacher = $assignment === null ? null : $this->curriculum->assignment($assignment)?->teacherId;
        $published = self::text($p, 'publishedAt');
        $effective = self::date($p, 'heldOn') ?? self::date($p, 'releaseOn')
            ?? ($published === null ? null : $this->calendar->dayOf(CarbonImmutable::parse($published))) ?? $this->calendar->today()->toDateString();
        $row = [
            'assessment_id' => $id, 'subject_id' => $subject, 'group_id' => $group, 'class_section_id' => self::text($p, 'classSectionId'),
            'teaching_assignment_id' => $assignment, 'teacher_id' => $teacher, 'branch_id' => self::text($p, 'branchId'), 'academic_year_id' => $year,
            'grading_period_id' => self::text($p, 'gradingPeriodId'), 'category' => self::text($p, 'category'), 'held_on' => self::date($p, 'heldOn'),
            'effective_on' => $effective, 'max_marks' => $max, 'exam_id' => self::text($p, 'examId'), 'submitted_at' => self::instant($p, 'submittedAt'),
            'published_at' => self::instant($p, 'publishedAt'),
        ];
        TenantDB::upsert('analytics_assessment_fact', $row, ['tenant_id', 'assessment_id'], array_values(array_diff(array_keys($row), ['assessment_id'])));
        TenantDB::table('analytics_mark_fact')->where('assessment_id', $id)->delete();
        $students = [];
        foreach (self::list($p, 'marks') as $m) {
            if (! is_array($m)) {
                continue;
            }
            $student = (string) self::text($m, 'studentId');
            $students[] = $student;
            $this->insertMark($id, $student, $subject, $group, $effective, $year, self::decimal($m, 'value'), self::text($m, 'special'), $max);
        }

        return array_values(array_unique($students));
    }

    private function insertMark(string $assessment, string $student, string $subject, string $group, string $effective, ?string $year, ?string $value, ?string $special, string $max): void
    {
        $zero = $special === 'ABS' || $special === 'CHEAT';
        TenantDB::upsert('analytics_mark_fact', [
            'assessment_id' => $assessment, 'student_id' => $student, 'subject_id' => $subject, 'group_id' => $group, 'effective_on' => $effective,
            'academic_year_id' => $year, 'earned' => $value ?? ($zero ? '0.00' : null), 'possible' => $max, 'special' => $special, 'counted' => $value !== null || $zero,
        ], ['tenant_id', 'assessment_id', 'student_id'], ['earned', 'special', 'counted', 'possible', 'effective_on']);
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function gradeAmended(array $p): array
    {
        $assessment = (string) self::text($p, 'assessmentId');
        $student = (string) self::text($p, 'studentId');
        $a = TenantDB::table('analytics_assessment_fact')->where('assessment_id', $assessment)->first(['subject_id', 'group_id', 'effective_on', 'academic_year_id', 'max_marks']);
        if ($a === null) {
            return [];
        }
        $this->insertMark($assessment, $student, (string) $a->subject_id, (string) $a->group_id, substr((string) $a->effective_on, 0, 10),
            $a->academic_year_id === null ? null : (string) $a->academic_year_id, self::decimal($p, 'newValue'), self::text($p, 'newSpecial'), (string) $a->max_marks);

        return [$student];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function attendance(array $p): array
    {
        $session = (string) self::text($p, 'sessionId');
        TenantDB::table('analytics_attendance_fact')->where('session_id', $session)->delete();
        $rows = [];
        foreach (self::list($p, 'records') as $r) {
            if (! is_array($r)) {
                continue;
            }
            $rows[(string) self::text($r, 'studentId')] = [
                'session_id' => $session, 'student_id' => (string) self::text($r, 'studentId'), 'on_date' => self::date($p, 'onDate'),
                'class_section_id' => self::text($p, 'classSectionId'), 'branch_id' => self::text($p, 'branchId'), 'subject_id' => self::text($p, 'subjectId'),
                'status' => self::text($r, 'status'),
            ];
        }
        if ($rows !== []) {
            TenantDB::insert('analytics_attendance_fact', array_values($rows));
        }

        return array_map(strval(...), array_keys($rows));
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function homeworkAssigned(array $p): array
    {
        $students = array_values(array_unique(array_map(strval(...), array_filter(self::list($p, 'studentIds'), is_string(...)))));
        $rows = array_map(fn (string $s): array => [
            'homework_id' => self::text($p, 'homeworkId'), 'student_id' => $s, 'subject_id' => self::text($p, 'subjectId'), 'class_section_id' => self::text($p, 'classSectionId'),
            'teacher_id' => self::text($p, 'teacherId'), 'due_at' => self::instant($p, 'dueAt'), 'max_marks' => self::decimal($p, 'maxMarks'),
        ], $students);
        if ($rows !== []) {
            TenantDB::upsert('analytics_homework_fact', $rows, ['tenant_id', 'homework_id', 'student_id'], [
                'subject_id' => new Expression('coalesce(values(subject_id), subject_id)'), 'class_section_id' => new Expression('coalesce(values(class_section_id), class_section_id)'),
                'teacher_id' => new Expression('coalesce(values(teacher_id), teacher_id)'), 'due_at' => new Expression('values(due_at)'),
                'max_marks' => new Expression('coalesce(values(max_marks), max_marks)'),
            ]);
        }

        return $students;
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function homeworkSubmitted(array $p): array
    {
        $student = (string) self::text($p, 'studentId');
        TenantDB::upsert('analytics_homework_fact', [
            'homework_id' => self::text($p, 'homeworkId'), 'student_id' => $student, 'subject_id' => self::text($p, 'subjectId'), 'due_at' => self::instant($p, 'dueAt'),
            'submitted_at' => self::instant($p, 'submittedAt'), 'late' => ($p['late'] ?? false) === true,
        ], ['tenant_id', 'homework_id', 'student_id'], [
            'submitted_at' => new Expression('values(submitted_at)'), 'late' => new Expression('values(late)'),
            'due_at' => new Expression('coalesce(due_at, values(due_at))'), 'subject_id' => new Expression('coalesce(subject_id, values(subject_id))'),
        ]);

        return [$student];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function homeworkGraded(array $p): array
    {
        $student = (string) self::text($p, 'studentId');
        TenantDB::upsert('analytics_homework_fact', [
            'homework_id' => self::text($p, 'homeworkId'), 'student_id' => $student, 'subject_id' => self::text($p, 'subjectId'), 'marks' => self::decimal($p, 'marks'),
            'max_marks' => self::decimal($p, 'maxMarks'), 'submitted_at' => self::instant($p, 'gradedAt'),
        ], ['tenant_id', 'homework_id', 'student_id'], [
            'marks' => new Expression('values(marks)'), 'max_marks' => new Expression('values(max_marks)'),
            'submitted_at' => new Expression('coalesce(submitted_at, values(submitted_at))'),
        ]);

        return [$student];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function attemptGraded(array $p, CarbonImmutable $at): array
    {
        $items = array_values(array_filter(self::list($p, 'items'), is_array(...)));
        if ($items === []) {
            return [];
        }
        $attempt = (string) self::text($p, 'attemptId');
        $student = (string) self::text($p, 'studentId');
        TenantDB::table('analytics_item_fact')->where('attempt_id', $attempt)->delete();
        $day = $this->calendar->dayOf($at);
        $rows = [];
        foreach ($items as $i) {
            $chosen = is_array($i['chosen'] ?? null) ? array_values(array_map(intval(...), $i['chosen'])) : [];
            $rows[(string) self::text($i, 'examQuestionId')] = [
                'attempt_id' => $attempt, 'exam_question_id' => self::text($i, 'examQuestionId'), 'exam_id' => self::text($p, 'examId'),
                'assessment_id' => self::text($p, 'assessmentId'), 'student_id' => $student, 'subject_id' => self::text($p, 'subjectId'),
                'question_id' => self::text($i, 'questionId'), 'unit_id' => self::text($i, 'unitId'), 'lesson_id' => self::text($i, 'lessonId'),
                'objective_id' => self::text($i, 'objectiveId'), 'earned' => self::decimal($i, 'earned'), 'possible' => self::decimal($i, 'possible'),
                'answered' => ($i['answered'] ?? false) === true, 'chosen' => json_encode($chosen, JSON_THROW_ON_ERROR), 'graded_on' => $day,
            ];
        }
        TenantDB::insert('analytics_item_fact', array_values($rows));

        return [$student];
    }

    // Engagement facts feed no early-warning rule, so these return no students to re-evaluate.

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function contentPublished(array $p): array
    {
        $from = self::text($p, 'visibleFrom');
        $day = $from === null ? $this->calendar->today()->toDateString() : $this->calendar->dayOf(CarbonImmutable::parse($from));
        $rows = array_map(static fn (string $c): array => ['content_id' => self::text($p, 'contentId'), 'class_section_id' => $c, 'published_on' => $day],
            array_values(array_unique(array_filter(self::list($p, 'classIds'), is_string(...)))));
        if ($rows !== []) {
            TenantDB::upsert('analytics_content_fact', $rows, ['tenant_id', 'content_id', 'class_section_id'],
                ['published_on' => new Expression('least(published_on, values(published_on))')]);
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function contentViewed(array $p): array
    {
        $at = self::text($p, 'viewedAt');
        TenantDB::insertOrIgnore('analytics_content_view_fact', [
            'content_id' => self::text($p, 'contentId'), 'student_id' => self::text($p, 'studentId'),
            'viewed_on' => $at === null ? $this->calendar->today()->toDateString() : $this->calendar->dayOf(CarbonImmutable::parse($at)),
        ]);

        return [];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function studentActive(array $p): array
    {
        TenantDB::insertOrIgnore('analytics_app_usage_fact', ['student_id' => self::text($p, 'studentId'), 'on_date' => self::date($p, 'onDate')]);

        return [];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function paymentPosted(array $p, CarbonImmutable $at): array
    {
        $student = self::text($p, 'studentId');
        $branch = $student === null ? null : ($this->people->studentBranches([$student])[$student] ?? null);
        TenantDB::insertOrIgnore('analytics_payment_fact', [
            'payment_id' => self::text($p, 'paymentId'), 'student_id' => $student, 'branch_id' => $branch, 'paid_on' => $this->calendar->dayOf($at),
            'amount_minor' => (int) ($p['amountMinor'] ?? 0), 'currency' => self::text($p, 'currency'), 'method' => self::text($p, 'method'),
        ]);

        return [];
    }

    /**
     * @param  array<string, mixed>  $p
     * @return list<string>
     */
    private function paymentReversed(array $p, CarbonImmutable $at): array
    {
        TenantDB::insertOrIgnore('analytics_payment_reversal_fact', [
            'reversal_id' => self::text($p, 'reversalId'), 'payment_id' => self::text($p, 'paymentId'), 'kind' => self::text($p, 'kind') ?? '',
            'amount_minor' => (int) ($p['amountMinor'] ?? 0), 'reversed_on' => $this->calendar->dayOf($at),
        ]);

        return [];
    }
}
