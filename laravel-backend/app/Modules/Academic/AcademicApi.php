<?php

declare(strict_types=1);

namespace App\Modules\Academic;

use App\Modules\Academic\Api\CalendarEventInfo;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Academic\Api\DepartmentScope;
use App\Modules\Academic\Api\GradeInfo;
use App\Modules\Academic\Api\GradingPeriodInfo;
use App\Modules\Academic\Api\RoomInfo;
use App\Modules\Academic\Api\SubjectInfo;
use App\Modules\Academic\Api\TermInfo;
use App\Modules\Academic\Api\YearInfo;
use App\Modules\Academic\Models\AcademicYear;
use App\Modules\Academic\Models\ClassSection;
use App\Modules\Academic\Models\GradeSubject;
use App\Modules\Academic\Models\GradingPeriod;
use App\Modules\Academic\Models\Room;
use App\Modules\Academic\Models\StructureNode;
use App\Modules\Academic\Models\Subject;
use App\Modules\Academic\Models\Term;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/** Public interface of the academic module (M1 structure) for people, curriculum, scheduling and grading (Kotlin `AcademicApi`). */
final readonly class AcademicApi
{
    public function __construct(private AcademicYears $years, private AcademicStructure $structure) {}

    public function year(string $id): ?YearInfo
    {
        $y = AcademicYear::query()->find($id);

        return $y === null ? null : self::yearInfo($y);
    }

    public function activeYear(string $branchId): ?YearInfo
    {
        $y = AcademicYear::query()->where('branch_id', $branchId)->where('status', AcademicYears::ACTIVE)->first();

        return $y === null ? null : self::yearInfo($y);
    }

    public function classInfo(string $id): ?ClassInfo
    {
        return $this->classes([$id])[$id] ?? null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ClassInfo>
     */
    public function classes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->classInfos(array_values(ClassSection::query()->whereIn('id', array_values(array_unique($ids)))->get()->all()));
    }

    /** @return list<ClassInfo> by code */
    public function classesOfYear(string $yearId): array
    {
        return array_values($this->classInfos(array_values(ClassSection::query()->where('academic_year_id', $yearId)->orderBy('code')->get()->all())));
    }

    public function classByCode(string $yearId, string $code): ?ClassInfo
    {
        $c = ClassSection::query()->where('academic_year_id', $yearId)->where('code', trim($code))->first();

        return $c === null ? null : ($this->classInfos([$c])[$c->id] ?? null);
    }

    public function subject(string $id): ?SubjectInfo
    {
        return $this->subjects([$id])[$id] ?? null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, SubjectInfo>
     */
    public function subjects(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Subject::query()->whereIn('id', array_values(array_unique($ids)))->get() as $s) {
            $out[$s->id] = self::subjectInfo($s);
        }

        return $out;
    }

    public function subjectByCode(string $code): ?SubjectInfo
    {
        $s = Subject::query()->where('code', strtoupper(trim($code)))->first();

        return $s === null ? null : self::subjectInfo($s);
    }

    public function gradeNode(string $id): ?GradeInfo
    {
        $n = StructureNode::query()->find($id);

        return $n === null ? null : self::gradeInfo($n);
    }

    public function gradeByCode(string $branchId, string $code): ?GradeInfo
    {
        $n = StructureNode::query()->where('branch_id', $branchId)->where('code', trim($code))->first();

        return $n === null ? null : self::gradeInfo($n);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, RoomInfo>
     */
    public function rooms(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Room::query()->whereIn('id', array_values(array_unique($ids)))->get() as $r) {
            $out[$r->id] = new RoomInfo($r->id, $r->branch_id, $r->code, $r->name, $r->capacity);
        }

        return $out;
    }

    /** @return list<string> classes (of years that are not closed) whose homeroom teacher is `$teacherId` */
    public function homeroomClasses(string $teacherId): array
    {
        $list = ClassSection::query()->where('homeroom_teacher_id', $teacherId)->get();
        if ($list->isEmpty()) {
            return [];
        }
        $open = AcademicYear::query()->withTrashed()->whereIn('id', $list->pluck('academic_year_id')->unique()->values()->all())
            ->where('status', '<>', AcademicYears::CLOSED)->pluck('id')->all();

        return array_values($list->filter(static fn (ClassSection $c): bool => in_array($c->academic_year_id, $open, true))->pluck('id')->all());
    }

    public function term(string $id): ?TermInfo
    {
        $t = Term::query()->find($id);

        return $t === null ? null : self::termInfo($t);
    }

    /** @return list<TermInfo> by ordinal */
    public function termsOfYear(string $yearId): array
    {
        return array_values(Term::query()->where('academic_year_id', $yearId)->orderBy('ordinal')->get()->map(self::termInfo(...))->all());
    }

    /** @return list<TermInfo> terms of the years in progress, by start */
    public function currentTerms(): array
    {
        $years = AcademicYear::query()->where('status', AcademicYears::ACTIVE)->pluck('id');

        return array_values(Term::query()->whereIn('academic_year_id', $years)->oldest('starts_on')->orderBy('id')->get()->map(self::termInfo(...))->all());
    }

    public function gradingPeriod(string $id): ?GradingPeriodInfo
    {
        $p = GradingPeriod::query()->find($id);

        return $p === null ? null : self::periodInfo($p);
    }

    /** @return list<GradingPeriodInfo> by start */
    public function gradingPeriodsOfYear(string $yearId): array
    {
        return array_values(GradingPeriod::query()->where('academic_year_id', $yearId)->oldest('starts_on')->get()->map(self::periodInfo(...))->all());
    }

    /** @return list<CalendarEventInfo> events overlapping `$from`..`$to` that apply to `$branchId` */
    public function events(string $branchId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $out = [];
        foreach ($this->structure->overlapping($from, $to) as $e) {
            if ($e->branch_ids === null || $e->branch_ids === [] || in_array($branchId, $e->branch_ids, true)) {
                $out[] = new CalendarEventInfo($e->id, $e->kind, $e->title, $e->starts_on, $e->ends_on, $e->branch_ids);
            }
        }

        return $out;
    }

    /** Weekly periods of `$subjectId` in `$gradeNodeId`, or null when not offered. */
    public function weeklyPeriods(string $gradeNodeId, string $subjectId): ?int
    {
        return GradeSubject::query()->where('grade_node_id', $gradeNodeId)->where('subject_id', $subjectId)->first()?->weekly_periods;
    }

    /** The grade a student is promoted to: the next leaf of the branch tree in display order, or null after the last. */
    public function nextGrade(string $gradeNodeId): ?GradeInfo
    {
        $node = StructureNode::query()->find($gradeNodeId);
        if ($node === null) {
            return null;
        }
        $ordered = $this->leavesInOrder($node->branch_id);
        foreach ($ordered as $i => $leaf) {
            if ($leaf->id === $gradeNodeId) {
                return isset($ordered[$i + 1]) ? self::gradeInfo($ordered[$i + 1]) : null;
            }
        }

        return null;
    }

    /** DEPARTMENT data scope of a structure node: its branch and the subjects offered in the grades beneath it. */
    public function departmentScope(string $nodeId): DepartmentScope
    {
        $root = StructureNode::query()->find($nodeId);
        if ($root === null) {
            return new DepartmentScope([], []);
        }
        $children = [];
        foreach (StructureNode::query()->where('branch_id', $root->branch_id)->orderBy('sort_order')->get() as $n) {
            $children[$n->parent_id ?? ''][] = $n->id;
        }
        $under = [$root->id => true];
        $queue = [$root->id];
        while ($queue !== []) {
            $id = array_shift($queue);
            foreach ($children[$id] ?? [] as $child) {
                if (! isset($under[$child])) {
                    $under[$child] = true;
                    $queue[] = $child;
                }
            }
        }
        /** @var list<string> $subjects */
        $subjects = GradeSubject::query()->whereIn('grade_node_id', array_keys($under))->distinct()->pluck('subject_id')->all();

        return new DepartmentScope([$root->branch_id], array_values(array_unique($subjects)));
    }

    /**
     * Creates a class in `$toYearId` for every class of `$fromYearId` (same grade, code and name)
     * unless one exists.
     *
     * @return array<string, string> old → new class ids
     */
    public function copyClasses(string $fromYearId, string $toYearId): array
    {
        return TenantDB::transaction(function () use ($fromYearId, $toYearId): array {
            $target = $this->years->year($toYearId);
            if ($target->status === AcademicYears::CLOSED) {
                throw new ConflictProblem('year-closed', 'Cannot copy classes into a closed year');
            }
            $existing = [];
            foreach (ClassSection::query()->where('academic_year_id', $toYearId)->get() as $c) {
                $existing[$c->code] = $c->id;
            }
            $out = [];
            foreach (ClassSection::query()->where('academic_year_id', $fromYearId)->orderBy('code')->get() as $c) {
                $out[$c->id] = $existing[$c->code] ?? ClassSection::query()->create([
                    'grade_node_id' => $c->grade_node_id, 'academic_year_id' => $toYearId, 'code' => $c->code, 'name' => $c->name,
                    'capacity' => $c->capacity, 'homeroom_teacher_id' => $c->homeroom_teacher_id, 'room_id' => $c->room_id,
                ])->id;
            }

            return $out;
        });
    }

    /** Closes `$closeYearId` and activates `$activateYearId` (rollover). */
    public function switchActiveYear(string $closeYearId, string $activateYearId): void
    {
        $this->years->switchActiveYear($closeYearId, $activateYearId);
    }

    /** @return list<StructureNode> leaves of the branch tree, depth-first in sort order: KG1, KG2, G1 … G12 */
    private function leavesInOrder(string $branchId): array
    {
        $children = [];
        foreach (StructureNode::query()->where('branch_id', $branchId)->orderBy('sort_order')->get() as $n) {
            $children[$n->parent_id ?? ''][] = $n;
        }
        $out = [];
        $walk = function (string $parent) use (&$walk, &$out, $children): void {
            $list = $children[$parent] ?? [];
            usort($list, static fn (StructureNode $a, StructureNode $b): int => [$a->sort_order, $a->code] <=> [$b->sort_order, $b->code]);
            foreach ($list as $n) {
                if (($children[$n->id] ?? []) === []) {
                    $out[] = $n;
                } else {
                    $walk($n->id);
                }
            }
        };
        $walk('');

        return $out;
    }

    /**
     * @param  list<ClassSection>  $list
     * @return array<string, ClassInfo>
     */
    private function classInfos(array $list): array
    {
        $branchOf = $this->structure->branchOfNodes(array_map(static fn (ClassSection $c): string => $c->grade_node_id, $list));
        $out = [];
        foreach ($list as $c) {
            $out[$c->id] = new ClassInfo($c->id, $c->code, $c->name, $c->grade_node_id, $c->academic_year_id, $branchOf[$c->grade_node_id] ?? '', $c->capacity, $c->homeroom_teacher_id);
        }

        return $out;
    }

    private static function yearInfo(AcademicYear $y): YearInfo
    {
        return new YearInfo($y->id, $y->branch_id, $y->name, $y->starts_on, $y->ends_on, $y->status);
    }

    private static function subjectInfo(Subject $s): SubjectInfo
    {
        return new SubjectInfo($s->id, $s->code, $s->name, $s->category);
    }

    private static function gradeInfo(StructureNode $n): GradeInfo
    {
        return new GradeInfo($n->id, $n->branch_id, $n->code, $n->name, $n->parent_id);
    }

    private static function termInfo(Term $t): TermInfo
    {
        return new TermInfo($t->id, $t->academic_year_id, $t->name, $t->starts_on, $t->ends_on);
    }

    private static function periodInfo(GradingPeriod $p): GradingPeriodInfo
    {
        return new GradingPeriodInfo($p->id, $p->academic_year_id, $p->term_id, $p->kind, $p->name, $p->starts_on, $p->ends_on);
    }
}
