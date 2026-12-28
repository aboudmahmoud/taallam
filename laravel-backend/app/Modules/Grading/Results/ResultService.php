<?php

declare(strict_types=1);

namespace App\Modules\Grading\Results;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\GradingPeriodInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Grading\Calc\Aggregation;
use App\Modules\Grading\Calc\CalcAssessment;
use App\Modules\Grading\Calc\CalcMark;
use App\Modules\Grading\Calc\CategoryKey;
use App\Modules\Grading\Calc\CategoryPart;
use App\Modules\Grading\Calc\GradeCalculator;
use App\Modules\Grading\Calc\ScaleKind;
use App\Modules\Grading\Calc\SchemeCategory;
use App\Modules\Grading\Calc\SchemeRules;
use App\Modules\Grading\Calc\SpecialMark;
use App\Modules\Grading\Calc\StudentResult;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\Grading\Models\GradingScheme;
use App\Modules\Grading\Models\Mark;
use App\Modules\Grading\Support\GradingAccess;
use App\Modules\Grading\Support\Num;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Grading schemes (R16.1) and results (R16.3, A16.1), Kotlin `ResultService`. Results are materialized from PUBLISHED
 * marks for each group (a class or an elective group) and subject: one row per student for the exam itself and for
 * every grading period whose dates contain the assessment's period (a month inside a term inside the year). They are
 * rebuilt for the group whenever its marks are published or amended, and when a scheme changes. Learners see a row from
 * its release date.
 *
 * @phpstan-type Filter array{periodKind: string, periodRef: string|null, from: CarbonImmutable|null, to: CarbonImmutable|null, classIds: list<string>}
 * @phpstan-type Computed array{result: StudentResult, classSize: int, classAverage: BigDecimal|null}
 */
final readonly class ResultService
{
    public const array PERIOD_KINDS = ['EXAM', 'MONTH', 'TERM', 'YEAR', 'RANGE'];

    public function __construct(private GradingAccess $access, private AcademicApi $academic, private CurriculumApi $curriculum, private AuditTrail $audit) {}

    // ─────────────── schemes ───────────────

    /** @return list<array<string, mixed>> */
    public function listSchemes(string $yearId, ?string $gradeNodeId, ?string $subjectId): array
    {
        return TenantDB::transaction(fn (): array => array_values(GradingScheme::query()->where('academic_year_id', $yearId)
            ->when($gradeNodeId !== null, static fn ($q) => $q->where('grade_node_id', $gradeNodeId))
            ->when($subjectId !== null, static fn ($q) => $q->where('subject_id', $subjectId))
            ->oldest('created_at')->get()->map(self::schemeJson(...))->all()));
    }

    /** @return array<string, mixed> */
    public function createScheme(SchemeInput $w): array
    {
        return TenantDB::transaction(function () use ($w): array {
            $year = $this->academic->year($w->academicYearId) ?? throw new NotFoundProblem('AcademicYear', $w->academicYearId);
            $this->checkOffice($year->branchId, $w->subjectId);
            self::validate($w);
            $track = $w->track === null || trim($w->track) === '' ? null : trim($w->track);
            $s = new GradingScheme([
                'academic_year_id' => $w->academicYearId, 'grade_node_id' => $w->gradeNodeId, 'subject_id' => $w->subjectId, 'track' => $track, 'scheme_version' => 1,
                ...self::columns($w),
            ]);
            $s->save();
            $this->snapshot($s);
            $this->audit->record('grading.scheme.create', 'GradingScheme', $s->id, after: ['academicYearId' => $s->academic_year_id, 'subjectId' => $s->subject_id, 'gradeNodeId' => $s->grade_node_id]);

            return self::schemeJson($s);
        });
    }

    /**
     * Saves a new scheme version and rebuilds the results it governs.
     *
     * @return array<string, mixed>
     */
    public function updateScheme(string $id, SchemeInput $w, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($id, $w, $expected): array {
            $s = GradingScheme::query()->lockForUpdate()->find($id) ?? throw new NotFoundProblem('GradingScheme', $id);
            $year = $this->academic->year($s->academic_year_id) ?? throw new NotFoundProblem('AcademicYear', $s->academic_year_id);
            $this->checkOffice($year->branchId, $s->subject_id);
            Versioning::checkModel($s, $expected);
            self::validate($w);
            $s->fill(self::columns($w));
            $s->scheme_version++;
            $s->save();
            $this->snapshot($s);
            $this->audit->record('grading.scheme.update', 'GradingScheme', $s->id, after: ['schemeVersion' => $s->scheme_version]);
            // Rebuild every group whose published assessments this scheme governs.
            $groups = TenantDB::table('grading_assessment')->where('academic_year_id', $s->academic_year_id)->where('batch_status', 'PUBLISHED')->whereNull('deleted_at')
                ->distinct()->get(['class_section_id', 'elective_group_id', 'subject_id', 'grade_node_id']);
            foreach ($groups as $r) {
                $group = (string) ($r->class_section_id ?? $r->elective_group_id);
                $grade = $r->grade_node_id === null ? null : (string) $r->grade_node_id;
                if ($this->schemeFor($s->academic_year_id, $grade, (string) $r->subject_id)?->id === $s->id) {
                    $this->recomputeGroup($group, (string) $r->subject_id);
                }
            }

            return self::schemeJson($s->refresh());
        });
    }

    /**
     * Results as this scheme would compute them for the chosen classes and period, from all entered marks.
     *
     * @param  Filter  $f
     * @return list<array<string, mixed>>
     */
    public function preview(string $id, array $f): array
    {
        return TenantDB::transaction(function () use ($id, $f): array {
            $s = GradingScheme::query()->find($id) ?? throw new NotFoundProblem('GradingScheme', $id);
            if ($f['classIds'] === []) {
                throw new DomainProblem('classes-required', 'Choose at least one class');
            }
            $out = [];
            foreach ($f['classIds'] as $classId) {
                $info = $this->academic->classInfo($classId) ?? throw new NotFoundProblem('Class', $classId);
                $this->checkOffice($info->branchId, $s->subject_id);
                $subjects = $s->subject_id !== null ? [$s->subject_id] : array_map(strval(...), TenantDB::table('grading_assessment')->where('class_section_id', $classId)
                    ->whereNull('deleted_at')->distinct()->pluck('subject_id')->all());
                foreach ($subjects as $subject) {
                    $chosen = $this->select($this->groupAssessments($classId, $subject, false), $f);
                    if ($chosen === null) {
                        continue;
                    }
                    foreach ($this->compute(Schemes::rules($s), $chosen, $this->groupStudents($chosen), false) as $c) {
                        $out[] = self::resultJson($c, $subject, $classId, $f['periodKind'], $f['periodRef'], $f['from'], $f['to'], false, null, $s->scheme_version);
                    }
                }
            }

            return $out;
        });
    }

    // ─────────────── results ───────────────

    /** @return list<array<string, mixed>> */
    public function results(?string $studentId, ?string $classId, ?string $subjectId, ?string $kind, ?string $ref, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        return TenantDB::transaction(function () use ($studentId, $classId, $subjectId, $kind, $ref, $from, $to): array {
            $learners = $this->access->learnerStudents();
            if ($studentId === null && $classId === null) {
                if ($learners === null || ($kind === 'RANGE' && count($learners) > 1)) {
                    throw new DomainProblem('student-or-class-required', 'Give a student or a class');
                }
                // A learner who names nobody means themself, a parent their children.
                if (count($learners) === 1) {
                    $studentId = $learners[0];
                }
            } elseif ($learners !== null && ($studentId === null || ! in_array($studentId, $learners, true))) {
                throw new NotFoundProblem('Student', $studentId ?? (string) $classId);
            }
            if ($kind === 'RANGE') {
                return $this->rangeResults($studentId, $classId, $subjectId, $from ?? throw new DomainProblem('from-required', 'Give the start date'),
                    $to ?? throw new DomainProblem('to-required', 'Give the end date'), $learners !== null);
            }
            $q = TenantDB::table('grading_result')
                ->when($studentId !== null, static fn ($q) => $q->where('student_id', $studentId))
                ->when($studentId === null && $learners !== null, static fn ($q) => $q->whereIn('student_id', $learners ?? []))
                ->when($classId !== null, static fn ($q) => $q->where('class_section_id', $classId))
                ->when($subjectId !== null, static fn ($q) => $q->where('subject_id', $subjectId))
                ->when($kind !== null, static fn ($q) => $q->where('period_kind', $kind))
                ->when($ref !== null, static fn ($q) => $q->where('period_ref', $ref))
                ->when($learners !== null, fn ($q) => $q->where('visible_from', '<=', $this->access->today()->toDateString()))
                ->orderBy('period_kind')->orderBy('subject_id')->orderByRaw('class_rank is null, class_rank')->limit(2000);
            $rows = $q->get();
            $exams = GradedAssessment::query()->findMany($rows->where('period_kind', 'EXAM')->pluck('period_ref')->unique())->keyBy('id');
            /** @var array<string, GradingPeriodInfo|null> $periods */
            $periods = [];
            foreach ($rows->where('period_kind', '<>', 'EXAM')->pluck('period_ref')->unique() as $id) {
                $periods[(string) $id] = $this->academic->gradingPeriod((string) $id);
            }
            $out = [];
            $sees = [];
            foreach ($rows as $r) {
                $key = $r->class_section_id.'|'.$r->subject_id;
                $sees[$key] ??= $learners !== null || $this->staffSees((string) $r->class_section_id, (string) $r->subject_id);
                if (! $sees[$key]) {
                    continue;
                }
                $breakdown = json_decode((string) $r->breakdown, true);
                $out[] = [
                    'studentId' => $r->student_id, 'subjectId' => $r->subject_id, 'classId' => $r->class_section_id, 'periodKind' => $r->period_kind, 'periodRef' => $r->period_ref,
                    'title' => $exams->get($r->period_ref)->title ?? ($periods[(string) $r->period_ref] ?? null)?->name, 'heldOn' => $exams->get($r->period_ref)?->held_on?->toDateString(),
                    'from' => ($periods[(string) $r->period_ref] ?? null)?->startsOn->toDateString(), 'to' => ($periods[(string) $r->period_ref] ?? null)?->endsOn->toDateString(),
                    'status' => $r->status, 'percent' => Num::json($r->percent === null ? null : (string) $r->percent),
                    'earned' => Num::json((string) $r->earned), 'possible' => Num::json((string) $r->possible), 'letter' => $r->letter,
                    'gpa' => Num::json($r->gpa === null ? null : (string) $r->gpa), 'passed' => $r->passed === null ? null : (bool) $r->passed,
                    'classRank' => $r->class_rank === null ? null : (int) $r->class_rank, 'classSize' => (int) $r->class_size,
                    'classAverage' => Num::json($r->class_average === null ? null : (string) $r->class_average), 'categoryBreakdown' => is_array($breakdown) ? $breakdown : [],
                    'published' => true, 'visibleFrom' => substr((string) $r->visible_from, 0, 10), 'schemeVersion' => $r->scheme_version === null ? null : (int) $r->scheme_version,
                ];
            }

            return $out;
        });
    }

    /** Rebuilds the results touched by `$a`: its group and subject, for the exam and every period containing it. */
    public function recomputeFor(GradedAssessment $a): void
    {
        $this->recomputeGroup((string) ($a->class_section_id ?? $a->elective_group_id), $a->subject_id);
    }

    /** Rebuilds all materialized results of one group and subject from its published assessments. */
    public function recomputeGroup(string $groupId, string $subjectId): void
    {
        TenantDB::transaction(function () use ($groupId, $subjectId): void {
            $published = $this->groupAssessments($groupId, $subjectId, true);
            TenantDB::table('grading_result')->where('class_section_id', $groupId)->where('subject_id', $subjectId)->delete();
            if ($published === []) {
                return;
            }
            $sample = $published[0];
            $scheme = $this->schemeFor($sample->academic_year_id, $sample->grade_node_id, $subjectId);
            $rules = $scheme === null ? Schemes::defaultRules() : Schemes::rules($scheme);
            $periods = [];
            foreach ($this->academic->gradingPeriodsOfYear($sample->academic_year_id) as $p) {
                $periods[$p->id] = $p;
            }
            $now = Instant::toDb($this->access->now());
            // Each published assessment on its own.
            foreach ($published as $a) {
                $key = CategoryKey::from($a->category_key);
                $examRules = new SchemeRules([new SchemeCategory($key, ['ar' => $key->value, 'en' => $key->value], BigDecimal::of(100), Aggregation::Average)],
                    $rules->scaleKind, $rules->passThreshold, $rules->rounding, $rules->decimals, $rules->rankMethod, $rules->absentPolicy, $rules->excusedPolicy, $rules->bands);
                $this->write($this->compute($examRules, [$a], $this->groupStudents([$a]), true), $groupId, $subjectId, 'EXAM', $a->id, [$a], $scheme, $now);
            }
            // Every grading period that contains at least one assessment's period.
            foreach ($periods as $p) {
                $inside = array_values(array_filter($published, static fn (GradedAssessment $a): bool => isset($periods[$a->grading_period_id]) && self::contains($p, $periods[$a->grading_period_id])));
                if ($inside === []) {
                    continue;
                }
                $kind = match ($p->kind) {
                    'MONTH' => 'MONTH',
                    'YEAR' => 'YEAR',
                    default => 'TERM',
                };
                $this->write($this->compute($rules, $inside, $this->groupStudents($inside), true), $groupId, $subjectId, $kind, $p->id, $inside, $scheme, $now);
            }
        });
    }

    /** The most specific scheme for a year, grade and subject: (grade, subject) → (grade) → (subject) → (year). */
    public function schemeFor(string $yearId, ?string $gradeNodeId, ?string $subjectId): ?GradingScheme
    {
        $all = GradingScheme::query()->where('academic_year_id', $yearId)->whereNull('track')->oldest('created_at')->get()->all();
        $pick = static function (callable $test) use ($all): ?GradingScheme {
            foreach ($all as $s) {
                if ($test($s)) {
                    return $s;
                }
            }

            return null;
        };

        return $pick(static fn (GradingScheme $s): bool => $gradeNodeId !== null && $subjectId !== null && $s->grade_node_id === $gradeNodeId && $s->subject_id === $subjectId)
            ?? $pick(static fn (GradingScheme $s): bool => $gradeNodeId !== null && $s->grade_node_id === $gradeNodeId && $s->subject_id === null)
            ?? $pick(static fn (GradingScheme $s): bool => $subjectId !== null && $s->grade_node_id === null && $s->subject_id === $subjectId)
            ?? $pick(static fn (GradingScheme $s): bool => $s->grade_node_id === null && $s->subject_id === null);
    }

    /**
     * The letter each percentage earns under the scheme of the student's current class (Kotlin `GradingApiService.letters`).
     *
     * @param  array<string, float>  $percentBySubject
     * @return array<string, string>
     */
    public function letters(string $classYearId, string $gradeNodeId, array $percentBySubject): array
    {
        $out = [];
        foreach ($percentBySubject as $subject => $percent) {
            $s = $this->schemeFor($classYearId, $gradeNodeId, (string) $subject);
            if ($s === null) {
                continue;
            }
            $rules = Schemes::rules($s);
            if ($rules->scaleKind !== ScaleKind::Letter && $rules->scaleKind !== ScaleKind::Gpa) {
                continue;
            }
            $letter = GradeCalculator::band($rules->bands, GradeCalculator::round($rules, BigDecimal::of(Num::of($percent))))?->letter;
            if ($letter !== null) {
                $out[(string) $subject] = $letter;
            }
        }

        return $out;
    }

    // ─────────────── internals ───────────────

    /**
     * @param  list<GradedAssessment>  $list
     * @param  list<string>  $students
     * @return list<Computed>
     */
    private function compute(SchemeRules $rules, array $list, array $students, bool $published): array
    {
        $ids = array_map(static fn (GradedAssessment $a): string => $a->id, $list);
        $marks = Mark::query()->whereIn('assessment_id', $ids)->when($published, static fn ($q) => $q->where('published', true))->get();
        $g = GradeCalculator::compute(
            $rules,
            array_map(static fn (GradedAssessment $a): CalcAssessment => new CalcAssessment($a->id, CategoryKey::from($a->category_key), BigDecimal::of($a->max_marks), $a->held_on?->toDateString()), $list),
            array_values($marks->map(static fn (Mark $m): CalcMark => new CalcMark($m->assessment_id, $m->student_id, $m->value === null ? null : BigDecimal::of($m->value),
                $m->special === null ? null : SpecialMark::from($m->special)))->all()),
            $students,
        );

        return array_map(static fn (StudentResult $r): array => ['result' => $r, 'classSize' => $g->classSize, 'classAverage' => $g->classAverage], $g->results);
    }

    /**
     * @param  list<Computed>  $rows
     * @param  list<GradedAssessment>  $list
     */
    private function write(array $rows, string $groupId, string $subjectId, string $kind, string $ref, array $list, ?GradingScheme $scheme, string $now): void
    {
        $releases = array_filter(array_map(static fn (GradedAssessment $a): ?string => $a->release_on?->toDateString(), $list));
        $visible = $releases === [] ? $this->access->today()->toDateString() : max($releases);
        $insert = [];
        foreach ($rows as $c) {
            $r = $c['result'];
            $insert[] = [
                'id' => (string) Str::uuid7(), 'student_id' => $r->studentId, 'subject_id' => $subjectId, 'class_section_id' => $groupId, 'period_kind' => $kind,
                'period_ref' => $ref, 'status' => $r->status->value, 'percent' => $r->percent === null ? null : (string) $r->percent, 'earned' => (string) $r->earned->toScale(2, RoundingMode::HalfUp),
                'possible' => (string) $r->possible->toScale(2, RoundingMode::HalfUp), 'letter' => $r->letter, 'gpa' => $r->gpa === null ? null : (string) $r->gpa,
                'passed' => $r->passed, 'class_rank' => $r->rank, 'class_size' => $c['classSize'], 'class_average' => $c['classAverage'] === null ? null : (string) $c['classAverage'],
                'breakdown' => json_encode(self::breakdownJson($r->breakdown), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'scheme_id' => $scheme?->id,
                'scheme_version' => $scheme?->scheme_version, 'visible_from' => $visible, 'computed_at' => $now,
            ];
        }
        foreach (array_chunk($insert, 500) as $chunk) {
            TenantDB::insert('grading_result', $chunk);
        }
    }

    /**
     * A RANGE period is computed on request from the published assessments held between the dates.
     *
     * @return list<array<string, mixed>>
     */
    private function rangeResults(?string $studentId, ?string $classId, ?string $subjectId, CarbonImmutable $from, CarbonImmutable $to, bool $learner): array
    {
        if ($to->lt($from)) {
            throw new DomainProblem('invalid-range', 'The end date is before the start');
        }
        $groups = $classId !== null ? [$classId] : array_map(strval(...), TenantDB::table('grading_result')->where('student_id', $studentId)->distinct()->pluck('class_section_id')->all());
        $out = [];
        $today = $this->access->today()->toDateString();
        foreach ($groups as $g) {
            $subjects = $subjectId !== null ? [$subjectId] : array_map(strval(...), TenantDB::table('grading_assessment')->whereRaw('coalesce(class_section_id, elective_group_id) = ?', [$g])
                ->where('batch_status', 'PUBLISHED')->whereNull('deleted_at')->distinct()->pluck('subject_id')->all());
            foreach ($subjects as $subject) {
                if (! $learner && ! $this->staffSees($g, $subject)) {
                    continue;
                }
                $inRange = array_values(array_filter($this->groupAssessments($g, $subject, true), static fn (GradedAssessment $a): bool => $a->held_on !== null
                    && $a->held_on->toDateString() >= $from->toDateString() && $a->held_on->toDateString() <= $to->toDateString()
                    && (! $learner || ($a->release_on !== null && $a->release_on->toDateString() <= $today))));
                if ($inRange === []) {
                    continue;
                }
                $scheme = $this->schemeFor($inRange[0]->academic_year_id, $inRange[0]->grade_node_id, $subject);
                foreach ($this->compute($scheme === null ? Schemes::defaultRules() : Schemes::rules($scheme), $inRange, $this->groupStudents($inRange), true) as $c) {
                    if ($studentId === null || $c['result']->studentId === $studentId) {
                        $out[] = self::resultJson($c, $subject, $g, 'RANGE', null, $from, $to, true, null, $scheme?->scheme_version);
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param  Computed  $c
     * @return array<string, mixed>
     */
    private static function resultJson(array $c, string $subject, string $group, string $kind, ?string $ref, ?CarbonImmutable $from, ?CarbonImmutable $to, bool $published, ?string $visible, ?int $version): array
    {
        $r = $c['result'];

        return [
            'studentId' => $r->studentId, 'subjectId' => $subject, 'classId' => $group, 'periodKind' => $kind, 'periodRef' => $ref, 'from' => $from?->toDateString(),
            'to' => $to?->toDateString(), 'status' => $r->status->value, 'percent' => Num::json($r->percent), 'earned' => Num::json($r->earned), 'possible' => Num::json($r->possible),
            'letter' => $r->letter, 'gpa' => Num::json($r->gpa), 'passed' => $r->passed, 'classRank' => $r->rank, 'classSize' => $c['classSize'],
            'classAverage' => Num::json($c['classAverage']), 'categoryBreakdown' => self::breakdownJson($r->breakdown), 'published' => $published, 'visibleFrom' => $visible,
            'schemeVersion' => $version,
        ];
    }

    /**
     * @param  list<CategoryPart>  $parts
     * @return list<array{key: string, percent: float, weight: float}>
     */
    private static function breakdownJson(array $parts): array
    {
        return array_map(static fn (CategoryPart $p): array => ['key' => $p->key->value, 'percent' => (float) (string) $p->percent, 'weight' => (float) (string) $p->weight], $parts);
    }

    /**
     * @param  list<GradedAssessment>  $all
     * @param  Filter  $f
     * @return list<GradedAssessment>|null
     */
    private function select(array $all, array $f): ?array
    {
        if ($f['periodKind'] === 'EXAM') {
            $list = array_filter($all, static fn (GradedAssessment $a): bool => $a->id === $f['periodRef']);
        } elseif ($f['periodKind'] === 'RANGE') {
            $from = ($f['from'] ?? throw new DomainProblem('from-required', 'Give the start date'))->toDateString();
            $to = ($f['to'] ?? throw new DomainProblem('to-required', 'Give the end date'))->toDateString();
            $list = array_filter($all, static fn (GradedAssessment $a): bool => $a->held_on !== null && $a->held_on->toDateString() >= $from && $a->held_on->toDateString() <= $to);
        } else {
            $p = ($f['periodRef'] === null ? null : $this->academic->gradingPeriod($f['periodRef'])) ?? throw new DomainProblem('period-required', 'Choose the grading period');
            $byId = [];
            foreach ($all as $a) {
                $byId[$a->grading_period_id] ??= $this->academic->gradingPeriod($a->grading_period_id);
            }
            $list = array_filter($all, static fn (GradedAssessment $a): bool => ($byId[$a->grading_period_id] ?? null) !== null && self::contains($p, $byId[$a->grading_period_id]));
        }

        return $list === [] ? null : array_values($list);
    }

    private static function contains(GradingPeriodInfo $outer, GradingPeriodInfo $inner): bool
    {
        return $outer->academicYearId === $inner->academicYearId && ! $inner->startsOn->lt($outer->startsOn) && ! $inner->endsOn->gt($outer->endsOn);
    }

    /** @return list<GradedAssessment> */
    private function groupAssessments(string $groupId, string $subjectId, bool $publishedOnly): array
    {
        return array_values(GradedAssessment::query()->whereRaw('coalesce(class_section_id, elective_group_id) = ?', [$groupId])->where('subject_id', $subjectId)
            ->when($publishedOnly, static fn ($q) => $q->where('batch_status', 'PUBLISHED'))
            ->orderByRaw('held_on is not null, held_on')->oldest('created_at')->get()->all());
    }

    /**
     * The group's students: the roster on the last assessment's date, plus anyone with a mark.
     *
     * @param  list<GradedAssessment>  $list
     * @return list<string>
     */
    private function groupStudents(array $list): array
    {
        if ($list === []) {
            return [];
        }
        $last = $list[0];
        foreach ($list as $a) {
            if (($a->held_on?->toDateString() ?? '0000-00-00') > ($last->held_on?->toDateString() ?? '0000-00-00')) {
                $last = $a;
            }
        }
        $roster = $this->curriculum->roster($last->teaching_assignment_id, $last->held_on ?? $this->access->today());
        $marked = array_map(strval(...), Mark::query()->whereIn('assessment_id', array_map(static fn (GradedAssessment $a): string => $a->id, $list))->distinct()->pluck('student_id')->all());

        return array_values(array_unique([...$roster, ...$marked]));
    }

    private function staffSees(string $groupId, string $subjectId): bool
    {
        if ($this->access->isTeacher()) {
            return in_array($groupId.'|'.$subjectId, $this->access->teacherGroups(), true);
        }
        $branch = $this->access->branchOfGroup($groupId);

        return $branch !== null && $this->access->officeSees($branch, $subjectId);
    }

    private function checkOffice(string $branchId, ?string $subjectId): void
    {
        $s = $this->access->scope();
        $ok = in_array($s->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT], true) && $this->access->officeSees($branchId, $subjectId);
        if (! $ok) {
            throw new NotFoundProblem('AcademicYear', $branchId);
        }
    }

    private static function validate(SchemeInput $w): void
    {
        if ($w->categories === []) {
            throw new DomainProblem('categories-required', 'Add at least one category');
        }
        $keys = array_map(static fn (SchemeCategory $c): string => $c->key->value, $w->categories);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new DomainProblem('duplicate-category', 'A category appears twice');
        }
        $hundred = BigDecimal::of(100);
        $anyWeight = false;
        foreach ($w->categories as $c) {
            if ($c->weight->isNegative() || $c->weight->isGreaterThan($hundred)) {
                throw new DomainProblem('invalid-weight', 'Weights are 0 to 100');
            }
            $anyWeight = $anyWeight || $c->weight->isPositive();
        }
        if (! $anyWeight) {
            throw new DomainProblem('invalid-weight', 'At least one category needs a weight');
        }
        foreach ($w->categories as $c) {
            if (in_array($c->aggregation, [Aggregation::BestOfN, Aggregation::DropLowestN], true) && ($c->n === null || $c->n < 1)) {
                throw new DomainProblem('n-required', 'Best-of and drop-lowest need N of at least 1');
            }
        }
        if ($w->decimals < 0 || $w->decimals > 4) {
            throw new DomainProblem('invalid-decimals', 'Decimals are 0 to 4');
        }
        if ($w->passThreshold->isNegative() || $w->passThreshold->isGreaterThan($hundred)) {
            throw new DomainProblem('invalid-pass-threshold', 'The pass mark is 0 to 100');
        }
        if (in_array($w->scaleKind, [ScaleKind::Letter, ScaleKind::Gpa], true) && $w->bands === []) {
            throw new DomainProblem('bands-required', 'Letter and GPA scales need bands');
        }
        foreach ($w->bands as $b) {
            if ($b->minPct->isGreaterThan($b->maxPct) || $b->minPct->isNegative() || $b->maxPct->isGreaterThan($hundred)) {
                throw new DomainProblem('invalid-band', 'A band runs from a lower to a higher percentage within 0 to 100');
            }
            if ($w->scaleKind === ScaleKind::Gpa && $b->gpaPoints === null) {
                throw new DomainProblem('invalid-band', 'GPA bands need points');
            }
        }
        $sorted = $w->bands;
        usort($sorted, static fn ($x, $y): int => $x->minPct->compareTo($y->minPct));
        for ($i = 1, $n = count($sorted); $i < $n; $i++) {
            if ($sorted[$i]->minPct->isLessThanOrEqualTo($sorted[$i - 1]->maxPct)) {
                throw new DomainProblem('overlapping-bands', 'Bands overlap');
            }
        }
    }

    /** @return array<string, mixed> */
    private static function columns(SchemeInput $w): array
    {
        return [
            'scale_kind' => $w->scaleKind->value, 'pass_threshold' => (string) $w->passThreshold, 'rounding' => $w->rounding->value, 'decimals' => $w->decimals,
            'rank_method' => $w->rankMethod->value, 'absent_policy' => $w->absentPolicy->value, 'excused_policy' => $w->excusedPolicy->value,
            'categories' => Schemes::categoriesJson($w->categories), 'bands' => Schemes::bandsJson($w->bands),
        ];
    }

    private function snapshot(GradingScheme $s): void
    {
        TenantDB::insert('grading_scheme_version', [
            'id' => (string) Str::uuid7(), 'scheme_id' => $s->id, 'number' => $s->scheme_version,
            'snapshot' => json_encode(self::schemeJson($s), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'created_at' => Instant::toDb($this->access->now()), 'created_by' => $this->access->userId(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function schemeJson(GradingScheme $s): array
    {
        return [
            'id' => $s->id, 'academicYearId' => $s->academic_year_id, 'gradeNodeId' => $s->grade_node_id, 'subjectId' => $s->subject_id, 'track' => $s->track,
            'schemeVersion' => $s->scheme_version, 'scaleKind' => $s->scale_kind, 'passThreshold' => Num::json($s->pass_threshold), 'rounding' => $s->rounding,
            'decimals' => $s->decimals, 'rankMethod' => $s->rank_method, 'absentPolicy' => $s->absent_policy, 'excusedPolicy' => $s->excused_policy,
            'categories' => Schemes::categoriesJson(Schemes::categories($s->categories)), 'bands' => Schemes::bandsJson(Schemes::bands($s->bands)), 'version' => $s->version,
        ];
    }
}
