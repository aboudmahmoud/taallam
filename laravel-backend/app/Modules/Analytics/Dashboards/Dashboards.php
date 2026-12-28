<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Dashboards;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Analytics\Api\PlatformFigures;
use App\Modules\Analytics\Students\StudentAnalytics;
use App\Modules\Analytics\Support\AnalyticsAccess;
use App\Modules\Analytics\Support\MarkFacts;
use App\Modules\Analytics\Support\Metrics;
use App\Modules\Analytics\Support\Period;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use stdClass;

/**
 * Dashboards (R30, Kotlin `Dashboards`): KPIs, bars, lines and lists for a student or child, a teacher, a class, a grade,
 * a branch, the institution, its collections and the platform.
 *
 * @phpstan-import-type Levels from MarkFacts
 *
 * @phpstan-type Widget array{key: string, type: string, title: array{ar: string, en: string}, data: array<string, mixed>}
 */
final readonly class Dashboards
{
    private const array WIDE = [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT];

    public function __construct(
        private PlatformFigures $platform,
        private MarkFacts $facts,
        private AnalyticsAccess $access,
        private StudentAnalytics $students,
        private AcademicApi $academic,
        private PeopleApi $people,
        private AnalyticsCalendar $calendar,
        private TenancyApi $tenancy,
    ) {}

    /** @return array{kind: string, generatedAt: string, filter: array<string, mixed>, widgets: list<Widget>} */
    public function build(string $kind, ?string $scopeId, Period $period): array
    {
        return TenantDB::transaction(function () use ($kind, $scopeId, $period): array {
            $widgets = match ($kind) {
                'me' => $this->me($scopeId, $period),
                'class' => $this->classDashboard($scopeId ?? throw new DomainProblem('scope-required', 'Choose the class'), $period),
                'grade' => $this->grade($scopeId ?? throw new DomainProblem('scope-required', 'Choose the grade'), $period),
                'branch' => $this->branch($scopeId ?? $this->singleBranch() ?? throw new DomainProblem('scope-required', 'Choose the branch'), $period),
                'institution' => $this->institution($period),
                'finance' => $this->finance($scopeId, $period),
                'platform' => array_map(static fn (array $f): array => self::widget($f['key'], 'KPI', $f['title'], ['value' => $f['value'], 'unit' => $f['unit']]), $this->platform->figures()),
                default => throw new DomainProblem('unknown-dashboard', "Unknown dashboard {$kind}"),
            };

            return ['kind' => $kind, 'generatedAt' => Instant::toJson($this->calendar->now()), 'filter' => [...$period->json(), 'scopeId' => $scopeId], 'widgets' => $widgets];
        });
    }

    private function singleBranch(): ?string
    {
        $s = $this->access->scope();

        return $s->kind === AccessScope::BRANCHES && count($s->branchIds) === 1 ? $s->branchIds[0] : null;
    }

    /**
     * @param  array<string, mixed>  $title
     * @param  array<string, mixed>  $data
     * @return Widget
     */
    private static function widget(string $key, string $type, array $title, array $data): array
    {
        /** @var array{ar: string, en: string} $title */
        return ['key' => $key, 'type' => $type, 'title' => $title, 'data' => $data];
    }

    /** @return Widget */
    private static function kpi(string $key, string $ar, string $en, mixed $value, ?string $unit = null): array
    {
        return self::widget($key, 'KPI', ['ar' => $ar, 'en' => $en], ['value' => $value, 'unit' => $unit]);
    }

    /**
     * @param  array<string, Levels>  $subjects
     * @return Widget
     */
    private function subjectBars(array $subjects): array
    {
        $names = $this->academic->subjects(array_map(strval(...), array_keys($subjects)));
        $bars = [];
        foreach ($subjects as $s => $l) {
            $bars[] = ['label' => $names[(string) $s]->name ?? null, 'refId' => (string) $s, 'value' => $l['average']];
        }
        usort($bars, static fn (array $a, array $b): int => strcmp((string) ($a['label']['ar'] ?? ''), (string) ($b['label']['ar'] ?? '')));

        return self::widget('subject-averages', 'BAR', ['ar' => 'متوسط المواد', 'en' => 'Subject averages'], ['unit' => 'percent', 'points' => $bars]);
    }

    /**
     * @param  Levels  $levels
     * @return Widget
     */
    private static function distribution(array $levels): array
    {
        return self::widget('distribution', 'BAR', ['ar' => 'توزيع المستويات', 'en' => 'Level distribution'],
            ['unit' => 'students', 'points' => array_map(static fn (array $b): array => ['label' => $b['bucket'], 'value' => $b['count']], $levels['distribution'])]);
    }

    /**
     * The rate of the whole period and its weekly trend (weeks from Monday), from one read of the records.
     *
     * @param  Closure(Builder): mixed  $where
     * @return array{rate: float|null, trend: Widget}
     */
    private function attendance(Closure $where, Period $period): array
    {
        $q = TenantDB::table('analytics_attendance_fact')->whereBetween('on_date', [$period->from->toDateString(), $period->to->toDateString()]);
        $where($q);
        $weeks = $q->groupByRaw('date_sub(on_date, interval weekday(on_date) day)')->orderByRaw('1')
            ->selectRaw("date_sub(on_date, interval weekday(on_date) day) as w, sum(status <> 'EXCUSED') as n, sum(status in ('PRESENT', 'LATE', 'EARLY_LEAVE')) as present")
            ->get()->all();
        $rate = static fn (int $all, int $present): ?float => $all === 0 ? null : Metrics::round2(100.0 * $present / $all);
        $all = 0;
        $present = 0;
        $points = [];
        foreach ($weeks as $w) {
            $all += (int) $w->n;
            $present += (int) $w->present;
            $points[] = ['x' => substr((string) $w->w, 0, 10), 'y' => $rate((int) $w->n, (int) $w->present)];
        }

        return ['rate' => $rate($all, $present), 'trend' => self::widget('attendance-trend', 'LINE', ['ar' => 'الحضور أسبوعيًا', 'en' => 'Weekly attendance'],
            ['unit' => 'percent', 'points' => $points])];
    }

    /**
     * @param  list<string>|null  $studentIds
     * @return Widget
     */
    private function warningList(?array $studentIds): array
    {
        $list = array_values(array_filter($this->students->warnings(null, null, true), static fn (array $w): bool => $studentIds === null || in_array($w['studentId'], $studentIds, true)));

        return self::widget('early-warnings', 'LIST', ['ar' => 'إنذارات مبكرة مفتوحة', 'en' => 'Open early warnings'], ['items' => array_map(static fn (array $w): array => [
            'id' => $w['id'], 'studentId' => $w['studentId'], 'studentName' => $w['studentName'], 'severity' => $w['severity'], 'message' => $w['message'],
        ], array_slice($list, 0, 20))]);
    }

    /** @return list<Widget> */
    private function me(?string $scopeId, Period $period): array
    {
        $s = $this->access->scope();
        if ($s->kind === AccessScope::SELF || $s->kind === AccessScope::CHILDREN) {
            $student = $scopeId ?? ($s->kind === AccessScope::SELF ? $s->personId : (count($s->studentIds) === 1 ? $s->studentIds[0] : null))
                ?? throw new DomainProblem('scope-required', 'Choose the child');
            $this->access->requireStudent($student);
            $perf = $this->students->subjects($student, $period);
            /** @var list<array{subjectId: string, subjectName: mixed, percent: float|null, classAverage: float|null}> $subjects */
            $subjects = $perf['subjects'];

            return [
                self::kpi('overall', 'المستوى العام', 'Overall level', Metrics::mean(array_values(array_filter(array_column($subjects, 'percent'), is_float(...)))), 'percent'),
                self::kpi('attendance', 'نسبة الحضور', 'Attendance', $this->attendance(static fn (Builder $q): Builder => $q->where('student_id', $student), $period)['rate'], 'percent'),
                self::widget('subjects', 'BAR', ['ar' => 'المواد', 'en' => 'Subjects'], ['unit' => 'percent', 'points' => array_map(static fn (array $x): array => [
                    'label' => $x['subjectName'], 'refId' => $x['subjectId'], 'value' => $x['percent'], 'compare' => $x['classAverage'],
                ], $subjects)]),
            ];
        }
        if ($s->kind === AccessScope::ASSIGNMENTS && $s->teacherId !== null) {
            $teacher = $s->teacherId;
            $groups = $this->access->teacherGroups($teacher);
            $all = $groups === [] ? MarkFacts::emptyLevels()
                : $this->facts->summarize($period, [], static fn (Builder $q): Builder => $q->whereIn('m.group_id', $groups)->where('a.teacher_id', $teacher))['overall'];
            $classes = $this->access->teacherClasses($teacher);

            return [
                self::kpi('students', 'طلابي', 'My students', $all['students']),
                self::kpi('average', 'متوسط فصولي', "My classes' average", $all['average'], 'percent'),
                self::kpi('attendance', 'حضور فصولي', "My classes' attendance",
                    $classes === [] ? null : $this->attendance(static fn (Builder $q): Builder => $q->whereIn('class_section_id', $classes), $period)['rate'], 'percent'),
                self::distribution($all),
                $this->warningList(null),
            ];
        }

        return $this->institution($period);
    }

    /** @return list<Widget> */
    private function classDashboard(string $classId, Period $period): array
    {
        $this->access->requireClass($classId);
        $levels = $this->facts->summarize($period, ['SUBJECT'], static fn (Builder $q): Builder => $q->where('m.group_id', $classId));
        $roster = $this->people->rosters([$classId], $this->calendar->today())[$classId] ?? [];
        $attendance = $this->attendance(static fn (Builder $q): Builder => $q->where('class_section_id', $classId), $period);

        return [
            self::kpi('students', 'عدد الطلاب', 'Students', count($roster)),
            self::kpi('average', 'متوسط الفصل', 'Class average', $levels['overall']['average'], 'percent'),
            self::kpi('pass-rate', 'نسبة النجاح', 'Pass rate', $levels['overall']['passRate'], 'percent'),
            self::kpi('attendance', 'نسبة الحضور', 'Attendance', $attendance['rate'], 'percent'),
            $this->subjectBars($levels['parts']['SUBJECT'] ?? []),
            self::distribution($levels['overall']),
            $attendance['trend'],
            $this->warningList($roster),
        ];
    }

    /** @return list<Widget> */
    private function grade(string $gradeNodeId, Period $period): array
    {
        $groups = TenantDB::table('analytics_assessment_fact')->whereBetween('effective_on', [$period->from->toDateString(), $period->to->toDateString()])
            ->distinct()->pluck('group_id')->map(static fn (mixed $v): string => (string) $v)->all();
        $branches = $this->access->branchFilter();
        $allowedGroups = $this->access->groupFilter();
        $classes = array_values(array_filter($this->academic->classes(array_values($groups)), static fn (ClassInfo $c): bool => $c->gradeNodeId === $gradeNodeId
            && ($branches === null || in_array($c->branchId, $branches, true)) && ($allowedGroups === null || in_array($c->id, $allowedGroups, true))));
        if ($classes === []) {
            return [self::kpi('classes', 'الفصول', 'Classes', 0)];
        }
        $ids = array_map(static fn ($c): string => $c->id, $classes);
        $codes = array_combine($ids, array_map(static fn ($c): string => $c->code, $classes));
        $levels = $this->facts->summarize($period, ['SUBJECT', 'GROUP'], static fn (Builder $q): Builder => $q->whereIn('m.group_id', $ids));
        $byClass = [];
        foreach ($levels['parts']['GROUP'] ?? [] as $g => $l) {
            $byClass[] = ['label' => $codes[(string) $g] ?? '', 'refId' => (string) $g, 'value' => $l['average']];
        }
        usort($byClass, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return [
            self::kpi('classes', 'الفصول', 'Classes', count($classes)),
            self::kpi('average', 'متوسط الصف', 'Grade average', $levels['overall']['average'], 'percent'),
            self::kpi('pass-rate', 'نسبة النجاح', 'Pass rate', $levels['overall']['passRate'], 'percent'),
            self::widget('class-averages', 'BAR', ['ar' => 'متوسط الفصول', 'en' => 'Class averages'], ['unit' => 'percent', 'points' => $byClass]),
            $this->subjectBars($levels['parts']['SUBJECT'] ?? []),
            self::distribution($levels['overall']),
        ];
    }

    /** @return list<Widget> */
    private function branch(string $branchId, Period $period): array
    {
        $allowed = $this->access->branchFilter();
        if (($allowed !== null && ! in_array($branchId, $allowed, true)) || ! in_array($this->access->scope()->kind, self::WIDE, true)) {
            throw new NotFoundProblem('Branch', $branchId);
        }
        $levels = $this->facts->summarize($period, ['SUBJECT'], static fn (Builder $q): Builder => $q->where('a.branch_id', $branchId));
        $warned = TenantDB::table('analytics_early_warning')->whereNull('resolved_at')->pluck('student_id')->map(static fn (mixed $v): string => (string) $v)->all();
        $branchOf = $this->people->studentBranches(array_values(array_unique($warned)));
        $open = count(array_filter($warned, static fn (string $s): bool => (string) ($branchOf[$s] ?? '') === $branchId));
        $attendance = $this->attendance(static fn (Builder $q): Builder => $q->where('branch_id', $branchId), $period);

        return [
            self::kpi('students', 'طلاب لهم نتائج', 'Students with results', $levels['overall']['students']),
            self::kpi('average', 'متوسط الفرع', 'Branch average', $levels['overall']['average'], 'percent'),
            self::kpi('pass-rate', 'نسبة النجاح', 'Pass rate', $levels['overall']['passRate'], 'percent'),
            self::kpi('attendance', 'نسبة الحضور', 'Attendance', $attendance['rate'], 'percent'),
            self::kpi('warnings', 'إنذارات مفتوحة', 'Open warnings', $open),
            $this->subjectBars($levels['parts']['SUBJECT'] ?? []),
            $attendance['trend'],
            self::distribution($levels['overall']),
        ];
    }

    /** @return list<Widget> */
    private function institution(Period $period): array
    {
        if (! in_array($this->access->scope()->kind, self::WIDE, true)) {
            throw new NotFoundProblem('Dashboard', 'institution');
        }
        $branches = $this->access->branchFilter();
        $levels = $branches === [] ? ['overall' => MarkFacts::emptyLevels(), 'parts' => []]
            : $this->facts->summarize($period, ['SUBJECT', 'BRANCH'], static fn (Builder $q): Builder => $branches === null ? $q : $q->whereIn('a.branch_id', $branches));
        $names = [];
        foreach ($this->tenancy->branches() as $b) {
            $names[$b->id] = $b->name;
        }
        $byBranch = [];
        foreach ($levels['parts']['BRANCH'] ?? [] as $b => $l) {
            $byBranch[] = ['label' => $names[(string) $b] ?? ['ar' => (string) $b, 'en' => (string) $b], 'refId' => (string) $b, 'value' => $l['average']];
        }
        $attendance = $this->attendance(static fn (Builder $q): Builder => match (true) {
            $branches === null => $q,
            $branches === [] => $q->whereRaw('false'),
            default => $q->whereIn('branch_id', $branches),
        }, $period);

        return [
            self::kpi('students', 'طلاب لهم نتائج', 'Students with results', $levels['overall']['students']),
            self::kpi('average', 'المتوسط العام', 'Overall average', $levels['overall']['average'], 'percent'),
            self::kpi('pass-rate', 'نسبة النجاح', 'Pass rate', $levels['overall']['passRate'], 'percent'),
            self::kpi('attendance', 'نسبة الحضور', 'Attendance', $attendance['rate'], 'percent'),
            self::widget('branch-averages', 'BAR', ['ar' => 'متوسط الفروع', 'en' => 'Branch averages'], ['unit' => 'percent', 'points' => $byBranch]),
            $this->subjectBars($levels['parts']['SUBJECT'] ?? []),
            $attendance['trend'],
        ];
    }

    /**
     * Collections in the range: needs the finance report permission on top of dashboards.
     *
     * @return list<Widget>
     */
    private function finance(?string $branchId, Period $period): array
    {
        Authz::require('finance:report:view');
        $allowed = $this->access->branchFilter();
        if ($branchId !== null && $allowed !== null && ! in_array($branchId, $allowed, true)) {
            throw new NotFoundProblem('Branch', $branchId);
        }
        $branches = $branchId !== null ? [$branchId] : $allowed;
        $range = [$period->from->toDateString(), $period->to->toDateString()];
        $scoped = static fn (Builder $q): Builder => match (true) {
            $branches === null => $q,
            $branches === [] => $q->whereRaw('false'),
            default => $q->whereIn('p.branch_id', $branches),
        };
        $payments = fn (): Builder => $scoped(TenantDB::table('analytics_payment_fact', 'p')->whereBetween('p.paid_on', $range));
        $collected = (int) $payments()->sum('p.amount_minor');
        $reversed = (int) $scoped(TenantDB::table('analytics_payment_reversal_fact', 'r')
            ->join('analytics_payment_fact as p', static fn (JoinClause $j): JoinClause => $j->on('p.tenant_id', '=', 'r.tenant_id')->on('p.payment_id', '=', 'r.payment_id'))
            ->whereBetween('r.reversed_on', $range))->sum('r.amount_minor');
        $byMethod = array_map(static fn (stdClass $r): array => ['label' => (string) $r->label, 'value' => (int) $r->total],
            $payments()->groupByRaw("coalesce(p.method, 'OTHER')")->orderByDesc('total')->selectRaw("coalesce(p.method, 'OTHER') as label, sum(p.amount_minor) as total")->get()->all());
        $daily = array_map(static fn (stdClass $r): array => ['x' => substr((string) $r->paid_on, 0, 10), 'y' => (int) $r->total],
            $payments()->groupBy('p.paid_on')->oldest('p.paid_on')->selectRaw('p.paid_on, sum(p.amount_minor) as total')->get()->all());
        $currency = (string) (TenantDB::table('analytics_payment_fact')->value('currency') ?? 'EGP');
        $unit = "minor:{$currency}";

        return [
            self::kpi('collected', 'المحصّل', 'Collected', $collected, $unit),
            self::kpi('reversed', 'المردود', 'Reversed', $reversed, $unit),
            self::kpi('net', 'الصافي', 'Net', $collected - $reversed, $unit),
            self::widget('by-method', 'PIE', ['ar' => 'حسب طريقة الدفع', 'en' => 'By payment method'], ['unit' => $unit, 'points' => array_values($byMethod)]),
            self::widget('daily', 'LINE', ['ar' => 'التحصيل اليومي', 'en' => 'Daily collections'], ['unit' => $unit, 'points' => array_values($daily)]),
        ];
    }
}
