<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Levels;

use App\Modules\Academic\AcademicApi;
use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Analytics\Support\AnalyticsAccess;
use App\Modules\Analytics\Support\Metrics;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\Api\StaffInfo;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * The three level tables: a student's level in the subjects, a student's attendance, and a teacher's level, each week by
 * week or month by month. A row is a person (or a subject), a column a period; every cell is worked out from the counted
 * marks and the registers of that period. The school week starts on Saturday.
 *
 * @phpstan-type Cell array{percent: float|null, level: string|null, marks: float|null, attendance: float|null, count: int}
 * @phpstan-type Row array{id: string|null, name: array<string, string|null>|null, detail: string|null, cells: list<Cell>, overall: Cell, direction: string}
 * @phpstan-type Table array{bucket: string, from: string, to: string, scale: list<array{level: string, from: float}>, periods: list<array{key: string, startsOn: string, endsOn: string}>, rows: list<Row>, average: Row}
 * @phpstan-type Facts array<string, array<string, array{0: float, 1: float}>>
 */
final readonly class LevelTables
{
    /** From this percentage up; below the last it is WEAK. */
    public const array MARKS = ['EXCELLENT' => 85.0, 'VERY_GOOD' => 75.0, 'GOOD' => 65.0, 'ACCEPTABLE' => 50.0, 'WEAK' => 0.0];

    /** Attendance is judged more strictly: a day a week away is already 80 %. */
    public const array ATTENDANCE = ['EXCELLENT' => 95.0, 'VERY_GOOD' => 90.0, 'GOOD' => 85.0, 'ACCEPTABLE' => 75.0, 'WEAK' => 0.0];

    /** A teacher's level: how their students do in what they teach, and how regularly those come. */
    public const array TEACHER_WEIGHTS = ['marks' => 70.0, 'attendance' => 30.0];

    private const int MAX_PERIODS = 60;

    public function __construct(
        private AnalyticsAccess $access,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private PeopleApi $people,
        private AnalyticsCalendar $calendar,
    ) {}

    /**
     * The students of a class (in one subject, or in all together), or the subjects of one student.
     *
     * @return Table
     */
    public function studentSubjects(?string $classId, ?string $studentId, ?string $subjectId, ?string $bucket, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return TenantDB::transaction(function () use ($classId, $studentId, $subjectId, $bucket, $from, $to): array {
            $p = $this->periods($bucket, $from, $to);
            $studentId ??= $this->access->ownStudent();
            if ($subjectId !== null) {
                $this->access->requireSubject($subjectId);
            }
            if ($studentId !== null) {
                $this->access->requireStudent($studentId);
                $facts = $this->marks($p, 'm.subject_id', static fn (Builder $q): Builder => $q->where('m.student_id', $studentId)
                    ->when($subjectId !== null, static fn (Builder $q): Builder => $q->where('m.subject_id', $subjectId)));
                $rows = [];
                foreach ($this->academic->subjects(array_map(strval(...), array_keys($facts))) as $id => $s) {
                    $rows[] = $this->row($p, (string) $id, $s->name, null, self::MARKS, $facts[$id] ?? [], null);
                }

                return $this->table($p, self::MARKS, $rows, false);
            }
            $students = $this->studentsOf($classId);
            $ids = array_keys($students);
            $facts = $ids === [] ? [] : $this->marks($p, 'm.student_id', static fn (Builder $q): Builder => $q->whereIn('m.student_id', $ids)
                ->when($subjectId !== null, static fn (Builder $q): Builder => $q->where('m.subject_id', $subjectId)));

            return $this->table($p, self::MARKS, array_map(fn (StudentSummary $s): array => $this->row($p, $s->id, $s->fullName, $s->studentCode, self::MARKS, $facts[$s->id] ?? [], null), array_values($students)));
        });
    }

    /**
     * The students of a class, or one student.
     *
     * @return Table
     */
    public function studentAttendance(?string $classId, ?string $studentId, ?string $bucket, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return TenantDB::transaction(function () use ($classId, $studentId, $bucket, $from, $to): array {
            $p = $this->periods($bucket, $from, $to);
            $studentId ??= $this->access->ownStudent();
            if ($studentId !== null) {
                $this->access->requireStudent($studentId);
                $students = $this->people->studentSummaries([$studentId]);
            } else {
                $students = array_values($this->studentsOf($classId));
            }
            $ids = array_map(static fn (StudentSummary $s): string => $s->id, $students);
            $facts = $ids === [] ? [] : $this->attendance($p, 'student_id', $ids);

            return $this->table($p, self::ATTENDANCE, array_map(fn (StudentSummary $s): array => $this->row($p, $s->id, $s->fullName, $s->studentCode, self::ATTENDANCE, null, $facts[$s->id] ?? []), $students));
        });
    }

    /**
     * The teachers the caller may see; a teacher sees only themself.
     *
     * @return Table
     */
    public function teachers(?string $branchId, ?string $bucket, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return TenantDB::transaction(function () use ($branchId, $bucket, $from, $to): array {
            $p = $this->periods($bucket, $from, $to);
            $scope = $this->access->scope();
            $only = $scope->kind === AccessScope::ASSIGNMENTS ? $scope->teacherId ?? '' : null;
            $subjects = $scope->kind === AccessScope::DEPARTMENT ? $scope->subjectIds : null;
            $teaching = array_values(array_filter($this->curriculum->activeAssignments($this->calendar->today(), $only),
                static fn (AssignmentInfo $a): bool => ($only === null || $a->teacherId === $only) && ($subjects === null || in_array($a->subjectId, $subjects, true))));
            $branches = $this->access->branchFilter();
            $staff = array_filter($this->people->staff(array_values(array_unique(array_map(static fn (AssignmentInfo $a): string => $a->teacherId, $teaching)))),
                static fn (StaffInfo $s): bool => ($branches === null || in_array($s->branchId, $branches, true)) && ($branchId === null || $s->branchId === $branchId));
            if ($staff === []) {
                return $this->table($p, self::MARKS, []);
            }
            $marks = $this->marks($p, 'a.teacher_id', static fn (Builder $q): Builder => $q->whereIn('a.teacher_id', array_keys($staff))
                ->when($subjects !== null, static fn (Builder $q): Builder => $q->whereIn('m.subject_id', $subjects ?? [])));
            $classes = [];
            $taught = [];
            foreach ($teaching as $a) {
                if ($a->classSectionId !== null) {
                    $classes[$a->teacherId][$a->classSectionId] = true;
                }
                $taught[$a->teacherId][$a->subjectId] = true;
            }
            $all = array_values(array_unique(array_merge([], ...array_map(array_keys(...), array_values($classes)))));
            $registers = $all === [] ? [] : $this->attendance($p, 'class_section_id', array_map(strval(...), $all));
            $names = $this->academic->subjects(array_values(array_unique(array_map(static fn (AssignmentInfo $a): string => $a->subjectId, $teaching))));
            $rows = [];
            foreach ($staff as $s) {
                $came = [];
                foreach (array_keys($classes[$s->id] ?? []) as $class) {
                    foreach ($registers[$class] ?? [] as $key => [$n, $of]) {
                        $came[$key] = [($came[$key][0] ?? 0.0) + $n, ($came[$key][1] ?? 0.0) + $of];
                    }
                }
                $detail = implode('، ', array_map(static fn (string|int $id): string => $names[$id]->name['ar'] ?? '', array_keys($taught[$s->id] ?? [])));
                $rows[] = $this->row($p, $s->id, $s->fullName, $detail, self::MARKS, $marks[$s->id] ?? [], $came);
            }

            return $this->table($p, self::MARKS, $rows);
        });
    }

    /** @param array<string, float> $scale */
    public static function level(?float $percent, array $scale = self::MARKS): ?string
    {
        if ($percent === null) {
            return null;
        }
        foreach ($scale as $level => $least) {
            if ($percent >= $least) {
                return $level;
            }
        }

        return 'WEAK';
    }

    /** @return array<string, StudentSummary> */
    private function studentsOf(?string $classId): array
    {
        if ($classId === null) {
            throw new DomainProblem('choose-class-or-student', 'Choose a class or a student');
        }
        $this->access->requireClass($classId);
        $out = [];
        foreach ($this->people->studentSummaries($this->people->rosters([$classId], $this->calendar->today())[$classId] ?? []) as $s) {
            $out[$s->id] = $s;
        }

        return $out;
    }

    /** Whole weeks or months; by default the last eight weeks or six months. */
    private function periods(?string $bucket, ?CarbonImmutable $from, ?CarbonImmutable $to): LevelPeriods
    {
        $unit = strtoupper($bucket ?? 'WEEK');
        if (! in_array($unit, ['WEEK', 'MONTH'], true)) {
            throw new DomainProblem('invalid-bucket', 'Bucket must be WEEK or MONTH');
        }
        $end = CarbonImmutable::parse(($to ?? $this->calendar->today())->toDateString());
        $start = $from === null ? ($unit === 'WEEK' ? $end->subWeeks(7) : $end->startOfMonth()->subMonths(5)) : CarbonImmutable::parse($from->toDateString());
        if ($start > $end) {
            throw new DomainProblem('invalid-range', 'The start date is after the end date');
        }
        if ($start->diffInDays($end) > self::MAX_PERIODS * ($unit === 'WEEK' ? 7 : 28)) {
            throw new DomainProblem('range-too-long', 'Choose a shorter range');
        }

        return new LevelPeriods($unit, $start, $end);
    }

    /**
     * Earned and possible marks by `$column` and period.
     *
     * @param  literal-string  $column
     * @param  callable(Builder): Builder  $where
     * @return Facts
     */
    private function marks(LevelPeriods $p, string $column, callable $where): array
    {
        $q = TenantDB::table('analytics_mark_fact', 'm')
            ->join('analytics_assessment_fact as a', static fn (JoinClause $j): JoinClause => $j->on('a.tenant_id', '=', 'm.tenant_id')->on('a.assessment_id', '=', 'm.assessment_id'))
            ->where('m.counted', true)->whereBetween('m.effective_on', $p->range());

        return self::byPeriod($p, $where($q)->groupBy($column, 'm.effective_on')
            ->selectRaw("{$column} as ref, m.effective_on as on_day, sum(m.earned) as got, sum(m.possible) as of_all")->get()->all());
    }

    /**
     * Days attended and days counted; an excused day is not counted.
     *
     * @param  literal-string  $column
     * @param  list<string>  $ids
     * @return Facts
     */
    private function attendance(LevelPeriods $p, string $column, array $ids): array
    {
        return self::byPeriod($p, TenantDB::table('analytics_attendance_fact')->whereIn($column, $ids)->whereBetween('on_date', $p->range())
            ->where('status', '<>', 'EXCUSED')->groupBy($column, 'on_date')
            ->selectRaw("{$column} as ref, on_date as on_day, sum(status in ('PRESENT','LATE','EARLY_LEAVE')) as got, count(*) as of_all")->get()->all());
    }

    /**
     * @param  array<\stdClass>  $rows
     * @return Facts
     */
    private static function byPeriod(LevelPeriods $p, array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $key = $p->keyOf(substr((string) $r->on_day, 0, 10));
            $ref = (string) $r->ref;
            $out[$ref][$key] = [($out[$ref][$key][0] ?? 0.0) + (float) $r->got, ($out[$ref][$key][1] ?? 0.0) + (float) $r->of_all];
        }

        return $out;
    }

    /**
     * @param  array<string, string|null>|null  $name
     * @param  array<string, float>  $scale
     * @param  array<string, array{0: float, 1: float}>|null  $marks  null when the table has none
     * @param  array<string, array{0: float, 1: float}>|null  $attendance
     * @return Row
     */
    private function row(LevelPeriods $p, ?string $id, ?array $name, ?string $detail, array $scale, ?array $marks, ?array $attendance): array
    {
        $cells = array_map(static fn (array $period): array => self::cell($scale, isset($marks[$period['key']]) ? [$marks[$period['key']]] : [], isset($attendance[$period['key']]) ? [$attendance[$period['key']]] : []), $p->all());

        return [
            'id' => $id, 'name' => $name, 'detail' => $detail, 'cells' => $cells, 'overall' => self::cell($scale, array_values($marks ?? []), array_values($attendance ?? [])),
            'direction' => Metrics::direction(array_values(array_filter(array_column($cells, 'percent'), is_float(...)))),
        ];
    }

    /**
     * @param  array<string, float>  $scale
     * @param  list<array{0: float, 1: float}>  $marks
     * @param  list<array{0: float, 1: float}>  $attendance
     * @return Cell
     */
    private static function cell(array $scale, array $marks, array $attendance): array
    {
        $m = Metrics::percent($marks);
        $a = Metrics::percent($attendance);
        // With one of the two missing the other counts alone, so the attendance table is the attendance itself.
        $percent = Metrics::composite(['marks' => $m, 'attendance' => $a], self::TEACHER_WEIGHTS);

        return ['percent' => $percent, 'level' => self::level($percent, $scale), 'marks' => $m, 'attendance' => $a, 'count' => (int) array_sum(array_column($attendance, 1))];
    }

    /**
     * @param  array<string, float>  $scale
     * @param  list<Row>  $rows
     * @return Table
     */
    private function table(LevelPeriods $p, array $scale, array $rows, bool $ranked = true): array
    {
        $name = static fn (array $r): string => (string) ($r['name']['ar'] ?? '');
        usort($rows, static fn (array $a, array $b): int => $ranked && $a['overall']['percent'] !== $b['overall']['percent']
            ? ($b['overall']['percent'] ?? -1.0) <=> ($a['overall']['percent'] ?? -1.0) : strcmp($name($a), $name($b)));
        $mean = static function (array $cells) use ($scale): array {
            $of = static fn (string $k): ?float => Metrics::mean(array_values(array_filter(array_column($cells, $k), is_float(...))));
            $percent = $of('percent');

            return ['percent' => $percent, 'level' => self::level($percent, $scale), 'marks' => $of('marks'), 'attendance' => $of('attendance'), 'count' => (int) array_sum(array_column($cells, 'count'))];
        };
        $cells = array_map(static fn (int $i): array => $mean(array_map(static fn (array $r): array => $r['cells'][$i], $rows)), array_keys($p->all()));

        return [
            'bucket' => $p->unit, 'from' => $p->range()[0], 'to' => $p->range()[1],
            'scale' => array_map(static fn (string $l, float $least): array => ['level' => $l, 'from' => $least], array_keys($scale), array_values($scale)),
            'periods' => $p->all(), 'rows' => $rows,
            'average' => ['id' => null, 'name' => null, 'detail' => null, 'cells' => $cells, 'overall' => $mean(array_column($rows, 'overall')),
                'direction' => Metrics::direction(array_values(array_filter(array_column($cells, 'percent'), is_float(...))))],
        ];
    }
}
