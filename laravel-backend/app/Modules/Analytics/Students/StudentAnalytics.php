<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Students;

use App\Modules\Academic\AcademicApi;
use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Analytics\Support\AnalyticsAccess;
use App\Modules\Analytics\Support\MarkFacts;
use App\Modules\Analytics\Support\Metrics;
use App\Modules\Analytics\Support\Period;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Grading\GradingApi;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use stdClass;

/**
 * M27: a student's levels, mastery, engagement and early warnings (Kotlin `StudentAnalytics`).
 *
 * @phpstan-import-type MarkRow from MarkFacts
 *
 * @phpstan-type Item array{student: string, unit: string|null, lesson: string|null, objective: string|null, earned: string, possible: string}
 */
final readonly class StudentAnalytics
{
    public function __construct(
        private MarkFacts $facts,
        private AnalyticsAccess $access,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private PeopleApi $people,
        private AnalyticsCalendar $calendar,
        private GradingApi $grading,
    ) {}

    /** @return array<string, mixed> */
    public function subjects(string $studentId, Period $period): array
    {
        return TenantDB::transaction(function () use ($studentId, $period): array {
            $this->access->requireStudent($studentId);
            $mine = $this->facts->load($period, static fn (Builder $q): Builder => $q->where('m.student_id', $studentId));
            if ($mine === []) {
                return ['studentId' => $studentId, 'filter' => $period->json(), 'subjects' => []];
            }
            $groups = array_values(array_unique(array_column($mine, 'groupId')));
            $subjects = array_values(array_unique(array_column($mine, 'subjectId')));
            $peers = $this->facts->load($period, static fn (Builder $q): Builder => $q->whereIn('m.group_id', $groups)->whereIn('m.subject_id', $subjects));
            $names = $this->academic->subjects($subjects);
            $bySubject = [];
            foreach ($mine as $r) {
                $bySubject[$r['subjectId']][] = $r;
            }
            $percents = [];
            foreach ($bySubject as $s => $rows) {
                $p = Metrics::percent(array_map(static fn (array $r): array => [$r['earned'], $r['possible']], $rows));
                if ($p !== null) {
                    $percents[(string) $s] = $p;
                }
            }
            $letters = $this->grading->letters($studentId, $percents);
            $out = [];
            foreach ($bySubject as $subject => $rows) {
                $subject = (string) $subject;
                $myGroups = array_unique(array_column($rows, 'groupId'));
                $classRows = array_values(array_filter($peers, static fn (array $r): bool => $r['subjectId'] === $subject && in_array($r['groupId'], $myGroups, true)));
                $byAssessment = [];
                foreach ($rows as $r) {
                    $byAssessment[$r['assessmentId']][] = $r;
                }
                $trend = [];
                $classTrend = [];
                foreach ($byAssessment as $a => $ar) {
                    $a = (string) $a;
                    $trend[] = ['x' => $ar[0]['on'], 'y' => Metrics::percent(array_map(static fn (array $r): array => [$r['earned'], $r['possible']], $ar)), 'refId' => $a];
                    $classTrend[] = ['x' => $ar[0]['on'], 'y' => Metrics::mean(array_values(MarkFacts::perStudent(array_values(array_filter($classRows,
                        static fn (array $r): bool => $r['assessmentId'] === $a))))), 'refId' => $a];
                }
                $out[] = [
                    'subjectId' => $subject, 'subjectName' => $names[$subject]->name ?? null, 'percent' => $percents[$subject] ?? null,
                    'classAverage' => Metrics::mean(array_values(MarkFacts::perStudent($classRows))), 'letter' => $letters[$subject] ?? null,
                    'trend' => $trend, 'classAverageTrend' => $classTrend,
                    'direction' => Metrics::direction(array_values(array_filter(array_column($trend, 'y'), is_float(...)))),
                ];
            }
            usort($out, static fn (array $a, array $b): int => strcmp((string) ($a['subjectName']['ar'] ?? ''), (string) ($b['subjectName']['ar'] ?? '')));

            return ['studentId' => $studentId, 'filter' => $period->json(), 'subjects' => $out];
        });
    }

    /**
     * @param  list<string>  $students
     * @return list<Item>
     */
    private function items(Period $period, ?string $subjectId, array $students): array
    {
        if ($students === []) {
            return [];
        }
        $q = TenantDB::table('analytics_item_fact')->whereIn('student_id', $students)
            ->whereBetween('graded_on', [$period->from->toDateString(), $period->to->toDateString()]);
        if ($subjectId !== null) {
            $q->where('subject_id', $subjectId);
        }
        if ($period->assessmentId !== null) {
            $q->where('assessment_id', $period->assessmentId);
        }

        return array_values(array_map(static fn (stdClass $r): array => [
            'student' => (string) $r->student_id, 'unit' => $r->unit_id === null ? null : (string) $r->unit_id, 'lesson' => $r->lesson_id === null ? null : (string) $r->lesson_id,
            'objective' => $r->objective_id === null ? null : (string) $r->objective_id, 'earned' => (string) $r->earned, 'possible' => (string) $r->possible,
        ], $q->get(['student_id', 'unit_id', 'lesson_id', 'objective_id', 'earned', 'possible'])->all()));
    }

    /** @return list<array<string, mixed>> */
    public function mastery(string $studentId, ?string $subjectId, Period $period): array
    {
        return TenantDB::transaction(function () use ($studentId, $subjectId, $period): array {
            $this->access->requireStudent($studentId);
            $mine = $this->items($period, $subjectId, [$studentId]);
            if ($mine === []) {
                return [];
            }
            $classId = $this->people->currentClasses([$studentId])[$studentId] ?? null;
            $classmates = $classId === null ? [] : array_values(array_diff($this->people->rosters([$classId], $this->calendar->today())[$classId] ?? [], [$studentId]));
            $classItems = [...$this->items($period, $subjectId, $classmates), ...$mine];
            $units = $this->curriculum->units(array_values(array_unique(array_filter(array_column($mine, 'unit'), is_string(...)))));
            $lessons = $this->curriculum->lessons(array_values(array_unique(array_filter(array_column($mine, 'lesson'), is_string(...)))));
            $objectives = $this->curriculum->objectives(array_values(array_unique(array_filter(array_column($mine, 'objective'), is_string(...)))));
            $rows = static function (string $level, string $key, callable $label) use ($mine, $classItems): array {
                $groups = [];
                foreach ($mine as $i) {
                    if ($i[$key] !== null) {
                        $groups[$i[$key]][] = [$i['earned'], $i['possible']];
                    }
                }
                $out = [];
                foreach ($groups as $ref => $marks) {
                    $ref = (string) $ref;
                    $pct = Metrics::percent($marks);
                    $cls = Metrics::percent(array_map(static fn (array $i): array => [$i['earned'], $i['possible']], array_filter($classItems, static fn (array $i): bool => $i[$key] === $ref)));
                    $out[] = ['level' => $level, 'refId' => $ref, 'label' => $label($ref), 'percent' => $pct, 'itemsAttempted' => count($marks), 'classPercent' => $cls,
                        'classification' => Metrics::classification($pct, count($marks))];
                }
                usort($out, static fn (array $a, array $b): int => ($a['percent'] ?? 101.0) <=> ($b['percent'] ?? 101.0));

                return $out;
            };

            return [
                ...$rows('UNIT', 'unit', static fn (string $id): ?array => $units[$id]->title ?? null),
                ...$rows('LESSON', 'lesson', static fn (string $id): ?array => $lessons[$id]->title ?? null),
                ...$rows('OBJECTIVE', 'objective', static fn (string $id): ?array => $objectives[$id]->text ?? null),
            ];
        });
    }

    /** @return array{score: float|null, components: array<string, float|null>, series: list<array<string, mixed>>} */
    public function engagement(string $studentId, ?CarbonImmutable $from, ?CarbonImmutable $to, ?string $bucket): array
    {
        return TenantDB::transaction(function () use ($studentId, $from, $to, $bucket): array {
            $this->access->requireStudent($studentId);
            $today = $this->calendar->today();
            $end = ($to ?? $today)->startOfDay();
            $start = ($from ?? $end->subDays(89))->startOfDay();
            if ($start > $end) {
                throw new DomainProblem('invalid-range', 'The start date is after the end date');
            }
            $unit = strtoupper($bucket ?? 'WEEK');
            if (! in_array($unit, ['DAY', 'WEEK', 'MONTH'], true)) {
                throw new DomainProblem('invalid-bucket', 'Bucket must be DAY, WEEK or MONTH');
            }
            if ($start->diffInDays($end) > 731) {
                throw new DomainProblem('range-too-long', 'At most two years');
            }
            // Weeks start on Saturday.
            $bucketOf = static fn (string $d): string => match ($unit) {
                'DAY' => $d,
                'WEEK' => CarbonImmutable::parse($d)->subDays((CarbonImmutable::parse($d)->dayOfWeekIso - 6 + 7) % 7)->toDateString(),
                default => substr($d, 0, 8).'01',
            };
            $range = [$start->toDateString(), $end->toDateString()];
            $att = array_values(array_filter(array_map(static fn (stdClass $r): array => [substr((string) $r->on_date, 0, 10), (string) $r->status],
                TenantDB::table('analytics_attendance_fact')->where('student_id', $studentId)->whereBetween('on_date', $range)->get(['on_date', 'status'])->all()),
                static fn (array $r): bool => $r[1] !== 'EXCUSED'));
            $zone = $this->calendar->zone();
            $todayStr = $today->toDateString();
            $hw = array_values(array_filter(array_map(fn (stdClass $r): array => [$this->calendar->dayOf(Instant::fromDb((string) $r->due_at)), $r->submitted_at !== null],
                TenantDB::table('analytics_homework_fact')->where('student_id', $studentId)
                    ->where('due_at', '>=', Instant::toDb(CarbonImmutable::parse($start->toDateString(), $zone)->utc()))
                    ->where('due_at', '<', Instant::toDb(CarbonImmutable::parse($end->addDay()->toDateString(), $zone)->utc()))->get(['due_at', 'submitted_at'])->all()),
                static fn (array $r): bool => $r[0] <= $todayStr));
            $exams = array_values(array_map(static fn (stdClass $r): array => [substr((string) $r->effective_on, 0, 10), ($r->special ?? '') !== 'ABS'],
                TenantDB::table('analytics_mark_fact')->where('student_id', $studentId)->where('counted', true)->whereBetween('effective_on', $range)->get(['effective_on', 'special'])->all()));
            // Reading and app use are measured from the student's own first day in the app. Someone who never signed in
            // (a nursery child, a family without a phone) is not measured, which is not the same as scoring zero.
            $first = TenantDB::table('analytics_app_usage_fact')->where('student_id', $studentId)->min('on_date');
            $firstUse = $first === null ? null : substr((string) $first, 0, 10);
            $content = [];
            $cls = $firstUse === null ? null : ($this->people->currentClasses([$studentId])[$studentId] ?? null);
            if ($cls !== null) {
                $content = array_values(array_map(static fn (stdClass $r): array => [substr((string) $r->published_on, 0, 10), $r->viewer !== null],
                    TenantDB::table('analytics_content_fact', 'c')
                        ->leftJoin('analytics_content_view_fact as v', static fn (JoinClause $j): JoinClause => $j->on('v.tenant_id', '=', 'c.tenant_id')
                            ->on('v.content_id', '=', 'c.content_id')->where('v.student_id', '=', $studentId))
                        ->where('c.class_section_id', $cls)
                        ->whereBetween('c.published_on', [max($range[0], $firstUse), min($range[1], $todayStr)])->get(['c.published_on', 'v.student_id as viewer'])->all()));
            }
            $usedOn = array_map(static fn (mixed $d): string => substr((string) $d, 0, 10),
                TenantDB::table('analytics_app_usage_fact')->where('student_id', $studentId)->whereBetween('on_date', $range)->pluck('on_date')->all());
            // App use is judged on class days: using it on a day off is neither expected nor counted.
            $usage = [];
            if ($firstUse !== null) {
                foreach (array_unique(array_column($att, 0)) as $d) {
                    if ($d >= $firstUse) {
                        $usage[] = [$d, in_array($d, $usedOn, true)];
                    }
                }
            }
            $attended = array_map(static fn (array $r): array => [$r[0], in_array($r[1], ['PRESENT', 'LATE', 'EARLY_LEAVE'], true)], $att);
            $measure = static function (callable $keep) use ($attended, $hw, $exams, $content, $usage): array {
                $share = static fn (array $rows): ?float => Metrics::share(array_values(array_map(static fn (array $r): bool => $r[1], array_filter($rows, static fn (array $r): bool => $keep($r[0])))));

                return ['attendance' => $share($attended), 'homework' => $share($hw), 'exams' => $share($exams), 'contentViews' => $share($content), 'appUsage' => $share($usage)];
            };
            $series = [];
            // Compared as days: `$end` is midnight in the institution's zone, the buckets are plain dates.
            for ($b = CarbonImmutable::parse($bucketOf($start->toDateString())); $b->toDateString() <= $end->toDateString(); $b = match ($unit) {
                'DAY' => $b->addDay(), 'WEEK' => $b->addWeek(), default => $b->addMonthNoOverflow()
            }) {
                $key = $b->toDateString();
                $in = static fn (string $d): bool => $bucketOf($d) === $key;
                $e = $measure($in);
                $series[] = [
                    'bucket' => $key, 'attendanceRate' => $e['attendance'], 'homeworkRate' => $e['homework'], 'examParticipation' => $e['exams'],
                    'contentViews' => count(array_filter($content, static fn (array $r): bool => $r[1] && $in($r[0]))),
                    'appActiveDays' => count(array_filter($usage, static fn (array $r): bool => $r[1] && $in($r[0]))), 'score' => Metrics::engagementScore($e),
                ];
            }
            $all = $measure(static fn (string $d): bool => true);

            return ['score' => Metrics::engagementScore($all), 'components' => $all, 'series' => $series];
        });
    }

    /**
     * Early warnings are for staff, who decide how to follow up; students and families get an empty list.
     *
     * @return list<array<string, mixed>>
     */
    public function warnings(?string $classId, ?string $studentId, bool $open): array
    {
        return TenantDB::transaction(function () use ($classId, $studentId, $open): array {
            if (in_array($this->access->scope()->kind, [AccessScope::SELF, AccessScope::CHILDREN], true)) {
                if ($studentId !== null) {
                    $this->access->requireStudent($studentId);
                }

                return [];
            }
            $students = null;
            if ($studentId !== null) {
                $this->access->requireStudent($studentId);
                $students = [$studentId];
            } elseif ($classId !== null) {
                $this->access->requireClass($classId);
                $students = $this->people->rosters([$classId], $this->calendar->today())[$classId] ?? [];
            }
            if ($students === []) {
                return [];
            }
            $q = TenantDB::table('analytics_early_warning');
            if ($open) {
                $q->whereNull('resolved_at');
            }
            if ($students !== null) {
                $q->whereIn('student_id', $students);
            }
            $rows = array_values($q->orderByRaw("case severity when 'CRITICAL' then 0 when 'WARNING' then 1 else 2 end")->latest('raised_at')->limit(1000)->get()->all());
            $visible = $students ?? $this->access->visibleStudents(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->student_id, $rows))));
            $shown = array_values(array_filter($rows, static fn (stdClass $r): bool => in_array((string) $r->student_id, $visible, true)));
            $names = [];
            foreach ($this->people->studentSummaries(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->student_id, $shown)))) as $s) {
                $names[$s->id] = $s->fullName;
            }

            return array_map(static fn (stdClass $r): array => [
                'id' => (string) $r->id, 'studentId' => (string) $r->student_id, 'studentName' => $names[(string) $r->student_id] ?? null, 'ruleKey' => (string) $r->rule_key,
                'severity' => (string) $r->severity, 'subjectId' => $r->subject_id === null ? null : (string) $r->subject_id,
                'message' => json_decode((string) $r->message, true, 512, JSON_THROW_ON_ERROR), 'evidence' => (object) json_decode((string) $r->evidence, true, 512, JSON_THROW_ON_ERROR),
                'raisedAt' => Instant::toJson(Instant::fromDb((string) $r->raised_at)),
                'resolvedAt' => $r->resolved_at === null ? null : Instant::toJson(Instant::fromDb((string) $r->resolved_at)),
            ], $shown);
        });
    }
}
