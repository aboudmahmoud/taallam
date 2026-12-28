<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Support;

use App\Platform\Tenancy\TenantDB;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use stdClass;

/**
 * Counted marks (mark_fact m joined to assessment_fact a) and the levels of students over them (Kotlin `MarkFacts`).
 *
 * @phpstan-type Levels array{students: int, average: float|null, passRate: float|null, distribution: list<array{bucket: string, count: int}>}
 * @phpstan-type MarkRow array{assessmentId: string, studentId: string, subjectId: string, groupId: string, on: string, earned: string, possible: string}
 */
final readonly class MarkFacts
{
    /** What marks can be broken down by. */
    public const array BY = ['SUBJECT' => 'm.subject_id', 'GROUP' => 'm.group_id', 'BRANCH' => 'a.branch_id', 'ASSESSMENT' => 'm.assessment_id'];

    /** @return Levels */
    public static function emptyLevels(): array
    {
        return ['students' => 0, 'average' => null, 'passRate' => null, 'distribution' => Metrics::distribution([])];
    }

    /**
     * Levels of the students with counted marks matching `$where`, overall and broken down by each of `$by`. The database
     * does the arithmetic (each student's Σ earned / Σ possible, then the mean over students), so a whole institution
     * costs a few hundred result rows rather than every mark in memory (AT-9.3). PostgreSQL's grouping sets become one
     * query per breakdown.
     *
     * @param  list<key-of<self::BY>>  $by
     * @param  Closure(Builder): mixed  $where
     * @return array{overall: Levels, parts: array<string, array<string, Levels>>}
     */
    public function summarize(Period $period, array $by, Closure $where): array
    {
        $overall = self::emptyLevels();
        $parts = [];
        foreach (['ALL', ...$by] as $dim) {
            $column = self::BY[$dim] ?? null;
            $level = $this->base($period, $where)->groupBy($column === null ? ['m.student_id'] : ['m.student_id', $column])
                ->selectRaw(($column ?? 'null').' as ref, round(100 * sum(m.earned) / nullif(sum(m.possible), 0), 2) as pct');
            $buckets = implode(', ', array_map(static fn (int $i): string => "sum(least(floor(pct / 10), 9) = {$i}) as b{$i}", range(0, 9)));
            $rows = $level->newQuery()->fromSub($level, 'l')->whereNotNull('pct')->groupBy('ref')
                ->selectRaw("ref, count(*) as n, sum(pct) as total, sum(pct >= ?) as pass, {$buckets}", [Metrics::PASS_PERCENT])->get()->all();
            foreach ($rows as $r) {
                $n = (int) $r->n;
                $levels = [
                    'students' => $n, 'average' => Metrics::round2((float) $r->total / $n), 'passRate' => Metrics::round2(100.0 * (int) $r->pass / $n),
                    'distribution' => array_map(static fn (string $label, int $i): array => ['bucket' => $label, 'count' => (int) $r->{"b{$i}"}], Metrics::buckets(), range(0, 9)),
                ];
                if ($dim === 'ALL') {
                    $overall = $levels;
                } elseif ($r->ref !== null) {
                    $parts[$dim][(string) $r->ref] = $levels;
                }
            }
        }

        return ['overall' => $overall, 'parts' => $parts];
    }

    /**
     * Counted marks matching `$where` inside the period, oldest first.
     *
     * @param  Closure(Builder): mixed  $where
     * @return list<MarkRow>
     */
    public function load(Period $period, Closure $where): array
    {
        return array_values(array_map(static fn (stdClass $r): array => [
            'assessmentId' => (string) $r->assessment_id, 'studentId' => (string) $r->student_id, 'subjectId' => (string) $r->subject_id,
            'groupId' => (string) $r->group_id, 'on' => substr((string) $r->effective_on, 0, 10), 'earned' => (string) $r->earned, 'possible' => (string) $r->possible,
        ], $this->base($period, $where)->oldest('m.effective_on')->orderBy('m.assessment_id')
            ->get(['m.assessment_id', 'm.student_id', 'm.subject_id', 'm.group_id', 'm.effective_on', 'm.earned', 'm.possible'])->all()));
    }

    /**
     * Per-student level over `$rows`.
     *
     * @param  list<MarkRow>  $rows
     * @return array<string, float>
     */
    public static function perStudent(array $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            $by[$r['studentId']][] = [$r['earned'], $r['possible']];
        }
        $out = [];
        foreach ($by as $s => $marks) {
            $p = Metrics::percent($marks);
            if ($p !== null) {
                $out[(string) $s] = $p;
            }
        }

        return $out;
    }

    /** @param Closure(Builder): mixed $where */
    private function base(Period $period, Closure $where): Builder
    {
        $q = TenantDB::table('analytics_mark_fact', 'm')
            ->join('analytics_assessment_fact as a', static fn (JoinClause $j): JoinClause => $j->on('a.tenant_id', '=', 'm.tenant_id')->on('a.assessment_id', '=', 'm.assessment_id'))
            ->where('m.counted', true)->whereBetween('m.effective_on', [$period->from->toDateString(), $period->to->toDateString()]);
        if ($period->assessmentId !== null) {
            $q->where('m.assessment_id', $period->assessmentId);
        }
        $where($q);

        return $q;
    }
}
