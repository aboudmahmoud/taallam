<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Subjects;

use App\Modules\Academic\AcademicApi;
use App\Modules\Analytics\Support\AnalyticsAccess;
use App\Modules\Analytics\Support\MarkFacts;
use App\Modules\Analytics\Support\Metrics;
use App\Modules\Analytics\Support\Period;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantDB;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use stdClass;

/** M29 subject analytics and item analysis (Kotlin `SubjectAnalyticsService`). */
final readonly class SubjectAnalytics
{
    public function __construct(
        private MarkFacts $facts,
        private AnalyticsAccess $access,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private PeopleApi $people,
    ) {}

    /** @return array<string, mixed> */
    public function subject(string $subjectId, ?string $classId, ?string $teacherId, Period $period): array
    {
        return TenantDB::transaction(function () use ($subjectId, $classId, $teacherId, $period): array {
            $this->access->requireSubject($subjectId);
            if ($classId !== null) {
                $this->access->requireClass($classId);
            }
            $filter = [...$period->json(), 'classId' => $classId, 'teacherId' => $teacherId];
            $branches = $this->access->branchFilter();
            $groups = $this->access->groupFilter();
            if ($branches === [] || $groups === []) {
                return $this->empty($subjectId, $filter);
            }
            $where = static function (Builder $q) use ($subjectId, $classId, $teacherId, $branches, $groups): Builder {
                $q->where('m.subject_id', $subjectId);
                if ($classId !== null) {
                    $q->where('m.group_id', $classId);
                }
                if ($teacherId !== null) {
                    $q->where('a.teacher_id', $teacherId);
                }
                if ($branches !== null) {
                    $q->whereIn('a.branch_id', $branches);
                }
                if ($groups !== null) {
                    $q->whereIn('m.group_id', $groups);
                }

                return $q;
            };
            $levels = $this->facts->summarize($period, ['GROUP'], $where);
            $teacherOf = [];
            foreach (TenantDB::table('analytics_assessment_fact')->where('subject_id', $subjectId)->whereNotNull('teacher_id')->oldest('effective_on')
                ->get(['group_id', 'teacher_id'])->all() as $r) {
                $teacherOf[(string) $r->group_id] = (string) $r->teacher_id;
            }
            $byGroup = $levels['parts']['GROUP'] ?? [];
            $ids = array_map(strval(...), array_keys($byGroup));
            $classes = $this->academic->classes($ids);
            $teachers = $this->people->staff(array_values(array_unique(array_values(array_filter(array_map(static fn (string $g): ?string => $teacherOf[$g] ?? null, $ids), is_string(...))))));
            $byClass = array_map(static function (string $g) use ($byGroup, $classes, $teacherOf, $teachers): array {
                $t = $teacherOf[$g] ?? null;

                return ['classSectionId' => $g, 'classCode' => $classes[$g]->code ?? null, 'teacherId' => $t, 'teacherName' => $t === null ? null : ($teachers[$t]->fullName ?? null),
                    'average' => $byGroup[$g]['average'], 'passRate' => $byGroup[$g]['passRate'], 'students' => $byGroup[$g]['students']];
            }, $ids);
            usort($byClass, static fn (array $a, array $b): int => strcmp((string) $a['classCode'], (string) $b['classCode']));
            $all = $levels['overall'];

            return [
                'subjectId' => $subjectId, 'filter' => $filter, 'students' => $all['students'], 'average' => $all['average'], 'passRate' => $all['passRate'],
                'distribution' => $all['distribution'], 'byClass' => $byClass,
                'hardestTopics' => $all['students'] === 0 ? [] : $this->hardestTopics($subjectId, $period, $where),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return array<string, mixed>
     */
    private function empty(string $subjectId, array $filter): array
    {
        return ['subjectId' => $subjectId, 'filter' => $filter, 'students' => 0, 'average' => null, 'passRate' => null, 'distribution' => Metrics::distribution([]),
            'byClass' => [], 'hardestTopics' => []];
    }

    /**
     * The five lessons (or units, where items carry no lesson) the students with marks matching `$where` did worst on,
     * from at least 5 answers.
     *
     * @param  callable(Builder): Builder  $where
     * @return list<array<string, mixed>>
     */
    private function hardestTopics(string $subjectId, Period $period, callable $where): array
    {
        $students = $where(TenantDB::table('analytics_mark_fact', 'm')
            ->join('analytics_assessment_fact as a', static fn (JoinClause $j): JoinClause => $j->on('a.tenant_id', '=', 'm.tenant_id')->on('a.assessment_id', '=', 'm.assessment_id'))
            ->where('m.counted', true)->whereBetween('m.effective_on', [$period->from->toDateString(), $period->to->toDateString()]))->select('m.student_id');
        $q = TenantDB::table('analytics_item_fact')->where('subject_id', $subjectId)->whereRaw('coalesce(lesson_id, unit_id) is not null')
            ->whereIn('student_id', $students)->whereBetween('graded_on', [$period->from->toDateString(), $period->to->toDateString()]);
        if ($period->assessmentId !== null) {
            $q->where('assessment_id', $period->assessmentId);
        }
        $rows = array_map(static fn (stdClass $r): array => [
            'ref' => (string) $r->ref, 'lesson' => (bool) $r->is_lesson, 'percent' => Metrics::percent([[(string) $r->earned, (string) $r->possible]]), 'n' => (int) $r->n,
        ], $q->groupByRaw('coalesce(lesson_id, unit_id), lesson_id is not null')->havingRaw('count(*) >= 5')
            ->selectRaw('coalesce(lesson_id, unit_id) as ref, lesson_id is not null as is_lesson, sum(earned) as earned, sum(possible) as possible, count(*) as n')->get()->all());
        usort($rows, static fn (array $a, array $b): int => ($a['percent'] ?? 101.0) <=> ($b['percent'] ?? 101.0));
        $rows = array_slice($rows, 0, 5);
        $lessons = $this->curriculum->lessons((array_column(array_filter($rows, static fn (array $r): bool => $r['lesson']), 'ref')));
        $units = $this->curriculum->units((array_column(array_filter($rows, static fn (array $r): bool => ! $r['lesson']), 'ref')));

        return array_map(static fn (array $r): array => [
            'level' => $r['lesson'] ? 'LESSON' : 'UNIT', 'refId' => $r['ref'], 'label' => $r['lesson'] ? ($lessons[$r['ref']]->title ?? null) : ($units[$r['ref']]->title ?? null),
            'percent' => $r['percent'], 'itemsAttempted' => $r['n'], 'classPercent' => $r['percent'], 'classification' => Metrics::classification($r['percent'], $r['n']),
        ], $rows);
    }

    /** @return list<array<string, mixed>> */
    public function itemAnalysis(string $examId): array
    {
        return TenantDB::transaction(function () use ($examId): array {
            $answers = array_values(array_map(static fn (stdClass $r): array => [
                'attempt' => (string) $r->attempt_id, 'student' => (string) $r->student_id, 'examQuestion' => (string) $r->exam_question_id, 'question' => (string) $r->question_id,
                'earned' => (float) $r->earned, 'possible' => (float) $r->possible, 'answered' => (bool) $r->answered,
                'chosen' => array_values(array_map(intval(...), (array) json_decode((string) $r->chosen, true, 512, JSON_THROW_ON_ERROR))),
            ], TenantDB::table('analytics_item_fact')->where('exam_id', $examId)->get()->all()));
            // Visible when the caller can see any of the exam's students (a teacher's classes, a branch, the tenant).
            if ($answers === [] || $this->access->visibleStudents(array_values(array_unique(array_column($answers, 'student')))) === []) {
                throw new NotFoundProblem('Exam', $examId);
            }
            $sums = [];
            foreach ($answers as $a) {
                $sums[$a['attempt']][0] = ($sums[$a['attempt']][0] ?? 0.0) + $a['earned'];
                $sums[$a['attempt']][1] = ($sums[$a['attempt']][1] ?? 0.0) + $a['possible'];
            }
            $totals = array_map(static fn (array $s): float => $s[1] == 0.0 ? 0.0 : $s[0] / $s[1], $sums);
            $byQuestion = [];
            foreach ($answers as $a) {
                $byQuestion[$a['examQuestion']][] = $a;
            }
            $out = [];
            foreach ($byQuestion as $eq => $list) {
                $stats = Metrics::itemAnalysis(array_map(static fn (array $a): array => [
                    'attempt' => $a['attempt'], 'score' => $a['possible'] == 0.0 ? 0.0 : $a['earned'] / $a['possible'], 'answered' => $a['answered'], 'chosen' => $a['chosen'],
                ], $list), $totals);
                $out[] = ['examQuestionId' => (string) $eq, 'questionId' => $list[0]['question'], 'n' => $stats['n'], 'difficultyIndex' => $stats['p'],
                    'discrimination' => $stats['d'], 'optionCounts' => (object) $stats['optionCounts'], 'flag' => $stats['flag']];
            }

            return $out;
        });
    }
}
