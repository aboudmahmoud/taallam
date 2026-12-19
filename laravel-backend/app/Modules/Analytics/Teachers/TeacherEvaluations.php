<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Teachers;

use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Analytics\Support\AnalyticsAccess;
use App\Modules\Analytics\Support\MarkFacts;
use App\Modules\Analytics\Support\Metrics;
use App\Modules\Analytics\Support\Period;
use App\Modules\Attendance\AttendanceApi;
use App\Modules\Curriculum\Api\CoverageInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;

/**
 * M28 teacher evaluation (Kotlin `TeacherEvaluations`): a weighted composite of results, their trend, curriculum
 * coverage, punctuality, grading turnaround, surveys and classroom observations.
 *
 * @phpstan-type Weights array{results: float, resultsTrend: float, coverage: float, punctuality: float, gradingTurnaround: float, surveys: float, observations: float}
 */
final readonly class TeacherEvaluations
{
    /** Surveys are shown only from this many responses, so no single student or parent can be singled out. */
    public const int MINIMUM_RESPONSES = 5;

    public const array DEFAULT_WEIGHTS = [
        'results' => 30.0, 'resultsTrend' => 10.0, 'coverage' => 15.0, 'punctuality' => 15.0, 'gradingTurnaround' => 10.0, 'surveys' => 10.0, 'observations' => 10.0,
    ];

    private const array COLUMNS = [
        'results' => 'results', 'resultsTrend' => 'results_trend', 'coverage' => 'coverage', 'punctuality' => 'punctuality',
        'gradingTurnaround' => 'grading_turnaround', 'surveys' => 'surveys', 'observations' => 'observations',
    ];

    public function __construct(
        private MarkFacts $facts,
        private AnalyticsAccess $access,
        private CurriculumApi $curriculum,
        private AttendanceApi $attendance,
        private PeopleApi $people,
        private AuditTrail $audit,
        private AnalyticsCalendar $calendar,
        private TenantContext $context,
    ) {}

    /** @return Weights */
    public function weights(): array
    {
        $r = TenantDB::table('analytics_teacher_weights')->first();
        if ($r === null) {
            return self::DEFAULT_WEIGHTS;
        }
        $out = [];
        foreach (self::COLUMNS as $key => $column) {
            $out[$key] = (float) $r->{$column};
        }

        /** @var Weights $out */
        return $out;
    }

    /**
     * @param  Weights  $w
     * @return Weights
     */
    public function putWeights(array $w): array
    {
        return TenantDB::transaction(function () use ($w): array {
            foreach ($w as $v) {
                if ($v < 0.0 || $v > 100.0 || is_nan($v)) {
                    throw new DomainProblem('invalid-weights', 'Each weight is between 0 and 100');
                }
            }
            if (abs(array_sum($w) - 100.0) > 0.01) {
                throw new DomainProblem('weights-must-total-100', 'The weights must add up to 100');
            }
            $before = $this->weights();
            $ctx = $this->context->require();
            $row = ['updated_at' => Instant::toDb($this->calendar->now()), 'updated_by' => $ctx->userId];
            foreach (self::COLUMNS as $key => $column) {
                $row[$column] = $w[$key];
            }
            TenantDB::upsert('analytics_teacher_weights', $row, ['tenant_id'], [...array_values(self::COLUMNS), 'updated_at', 'updated_by',
                'version' => new Expression('version + 1')]);
            $this->audit->record('analytics.teacher-weights.update', 'TeacherEvaluationWeights', $ctx->requireTenant(), $before, $w);

            return $w;
        });
    }

    /** @return array<string, mixed> */
    public function evaluate(string $teacherId, Period $period): array
    {
        return TenantDB::transaction(function () use ($teacherId, $period): array {
            $this->access->requireTeacher($teacherId);
            if ($period->assessmentId !== null) {
                throw new DomainProblem('period-kind-unsupported', 'Teacher evaluation covers a date range, not one exam');
            }
            $weights = $this->weights();
            $days = (int) $period->from->diffInDays($period->to) + 1;
            $results = $this->classResults($teacherId, $period->from, $period->to);
            $earlier = $this->classResults($teacherId, $period->from->subDays($days), $period->from->subDay());
            $resultsScore = Metrics::mean(array_values($results));
            $delta = $resultsScore !== null && $earlier !== [] ? Metrics::round2($resultsScore - (float) Metrics::mean(array_values($earlier))) : null;
            $today = $this->calendar->today();
            $cov = array_values(array_filter($this->curriculum->coverageOf($teacherId, $period->to < $today ? $period->to : $today), static fn (CoverageInfo $c): bool => $c->plannedToDate > 0));
            $coverageRaw = $cov === [] ? null
                : Metrics::round2(array_sum(array_map(static fn ($c): float => 100.0 * min($c->taughtToDate, $c->plannedToDate) / $c->plannedToDate, $cov)) / count($cov));
            $staffDays = $this->attendance->staffStatusCounts($teacherId, $period->from, $period->to);
            $absent = $staffDays['ABSENT'] ?? 0;
            $present = $staffDays['PRESENT'] ?? 0;
            $late = $staffDays['LATE'] ?? 0;
            $days = $present + $late + $absent;
            [$turnaround, $turnaroundN] = $this->turnaroundHours($teacherId, $period->from, $period->to);
            $zone = $this->calendar->zone();
            [$surveyMean, $surveyN] = self::means(TenantDB::table('analytics_survey_response')->where('teacher_id', $teacherId)
                ->where('created_at', '>=', Instant::toDb(CarbonImmutable::parse($period->from->toDateString(), $zone)->utc()))
                ->where('created_at', '<', Instant::toDb(CarbonImmutable::parse($period->to->addDay()->toDateString(), $zone)->utc())));
            [$obsMean, $obsN] = self::means(TenantDB::table('analytics_observation')->where('teacher_id', $teacherId)
                ->where('observed_on', '>=', $period->from->toDateString())->where('observed_on', '<', $period->to->addDay()->toDateString()));
            $surveysShown = $surveyN >= self::MINIMUM_RESPONSES;
            $components = [
                ['key' => 'results', 'score' => $resultsScore, 'raw' => $resultsScore, 'unit' => 'percent', 'count' => count($results)],
                ['key' => 'resultsTrend', 'score' => $delta === null ? null : Metrics::trendScore($delta), 'raw' => $delta, 'unit' => 'points', 'count' => count($earlier)],
                ['key' => 'coverage', 'score' => $coverageRaw, 'raw' => $coverageRaw, 'unit' => 'percent', 'count' => count($cov)],
                ['key' => 'punctuality', 'score' => Metrics::punctualityScore($present, $late, $absent), 'raw' => $days > 0 ? (float) $days : null, 'unit' => 'days', 'count' => $days],
                ['key' => 'gradingTurnaround', 'score' => $turnaround === null ? null : Metrics::turnaroundScore($turnaround), 'raw' => $turnaround, 'unit' => 'hours', 'count' => $turnaroundN],
                ['key' => 'surveys', 'score' => $surveysShown && $surveyMean !== null ? Metrics::scaleScore($surveyMean) : null, 'raw' => $surveysShown ? $surveyMean : null,
                    'unit' => 'scale-1-5', 'count' => $surveysShown ? $surveyN : 0],
                ['key' => 'observations', 'score' => $obsMean === null ? null : Metrics::scaleScore($obsMean), 'raw' => $obsMean, 'unit' => 'scale-1-5', 'count' => $obsN],
            ];
            $composite = Metrics::composite(array_column($components, 'score', 'key'), $weights);
            $trend = [];
            for ($m = $period->from->startOfMonth(); $m <= $period->to; $m = $m->addMonthNoOverflow()) {
                $last = $m->endOfMonth()->startOfDay();
                $r = $this->classResults($teacherId, $m < $period->from ? $period->from : $m, $last > $period->to ? $period->to : $last);
                $trend[] = ['x' => $m->format('Y-m'), 'y' => Metrics::mean(array_values($r)), 'refId' => null];
            }

            return [
                'teacherId' => $teacherId, 'teacherName' => $this->people->staff([$teacherId])[$teacherId]->fullName ?? null,
                'filter' => ['periodKind' => $period->kind, 'from' => $period->from->toDateString(), 'to' => $period->to->toDateString()],
                'composite' => $composite, 'weights' => $weights, 'components' => $components, 'trend' => $trend,
            ];
        });
    }

    /** @return array<string, float> the class average of each of the teacher's published assessments in the range */
    private function classResults(string $teacherId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($from > $to) {
            return [];
        }
        $out = [];
        foreach ($this->facts->summarize(Period::range($from, $to), ['ASSESSMENT'], static fn (Builder $q): Builder => $q->where('a.teacher_id', $teacherId))['parts']['ASSESSMENT'] ?? [] as $a => $l) {
            if ($l['average'] !== null) {
                $out[(string) $a] = $l['average'];
            }
        }

        return $out;
    }

    /** @return array{0: float|null, 1: int} mean hours from the end of the assessment day to the teacher's submission of marks (else publication) */
    private function turnaroundHours(string $teacherId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $zone = $this->calendar->zone();
        $hours = [];
        foreach (TenantDB::table('analytics_assessment_fact')->where('teacher_id', $teacherId)->whereBetween('held_on', [$from->toDateString(), $to->toDateString()])
            ->where(static fn (Builder $w): Builder => $w->whereNotNull('submitted_at')->orWhereNotNull('published_at'))->get(['held_on', 'submitted_at', 'published_at'])->all() as $r) {
            $due = CarbonImmutable::parse(substr((string) $r->held_on, 0, 10), $zone)->addDay();
            $at = CarbonImmutable::instance(Instant::fromDb((string) ($r->submitted_at ?? $r->published_at)));
            $hours[] = max(0, intdiv($at->getTimestamp() - $due->getTimestamp(), 60)) / 60.0;
        }

        return [$hours === [] ? null : Metrics::round2(array_sum($hours) / count($hours)), count($hours)];
    }

    /** @return array{0: float|null, 1: int} */
    private static function means(Builder $q): array
    {
        $r = $q->selectRaw('avg(mean_score) as m, count(*) as n')->first();

        return [$r === null || $r->m === null ? null : Metrics::round2((float) $r->m), (int) ($r->n ?? 0)];
    }
}
