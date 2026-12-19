<?php

declare(strict_types=1);

namespace App\Modules\Curriculum\Assignments;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Academic\Api\SubjectInfo;
use App\Modules\Curriculum\Models\ElectiveGroup;
use App\Modules\Curriculum\Models\ElectiveMember;
use App\Modules\Curriculum\Models\TeachingAssignment;
use App\Modules\People\Api\StaffInfo;
use App\Modules\People\Api\TeachingScopeProvider;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * M4 (Kotlin `AssignmentService`): teacher–subject–class/elective assignments with history, rosters as of a date and the
 * ASSIGNMENTS data scope of teachers.
 *
 * @phpstan-type AssignmentInput array{academicYearId: string, teacherId: string, subjectId: string, classSectionId: string|null, electiveGroupId: string|null, role: string, validFrom: CarbonImmutable, validTo: CarbonImmutable|null}
 */
final readonly class AssignmentService implements TeachingScopeProvider
{
    public const array ROLES = ['PRIMARY', 'ASSISTANT'];

    public function __construct(
        private AcademicApi $academic,
        private PeopleApi $people,
        private AuditTrail $audit,
        private ScopeResolver $scope,
        private TenantContext $context,
    ) {}

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay();
    }

    /** @return list<TeachingAssignment> */
    public function list(?string $yearId, ?string $teacherId, ?string $classId, ?CarbonImmutable $asOf): array
    {
        $q = TeachingAssignment::query();
        if ($teacherId !== null) {
            $q->where('teacher_id', $teacherId);
        }
        if ($yearId !== null) {
            $q->where('academic_year_id', $yearId);
        }
        if ($classId !== null) {
            $q->where('class_section_id', $classId);
        }
        if ($asOf instanceof CarbonImmutable) {
            self::activeOnQuery($q, $asOf);
        }
        $visible = $this->visibleFilter();
        $list = array_values(array_filter($q->get()->all(), $visible));
        usort($list, static fn (TeachingAssignment $a, TeachingAssignment $b): int => [$a->academic_year_id, $a->class_section_id ?? '', $a->subject_id, $a->valid_from->toDateString()]
            <=> [$b->academic_year_id, $b->class_section_id ?? '', $b->subject_id, $b->valid_from->toDateString()]);

        return $list;
    }

    /** @param AssignmentInput $input */
    public function create(array $input): TeachingAssignment
    {
        return TenantDB::transaction(function () use ($input): TeachingAssignment {
            $year = $this->academic->year($input['academicYearId']) ?? throw new NotFoundProblem('AcademicYear', $input['academicYearId']);
            $this->scope->requireBranch($year->branchId);
            if ($year->status === 'CLOSED') {
                throw new ConflictProblem('year-closed', 'Assignments of a closed year cannot change');
            }
            if (($input['classSectionId'] === null) === ($input['electiveGroupId'] === null)) {
                throw new DomainProblem('target-required', 'Give exactly one of classSectionId or electiveGroupId');
            }
            $teacher = $this->people->staff([$input['teacherId']])[$input['teacherId']] ?? throw new NotFoundProblem('Staff', $input['teacherId']);
            if ($teacher->branchId !== $year->branchId) {
                throw new DomainProblem('branch-mismatch', 'The teacher works in another branch');
            }
            if (! $this->academic->subject($input['subjectId']) instanceof SubjectInfo) {
                throw new NotFoundProblem('Subject', $input['subjectId']);
            }
            if ($input['classSectionId'] !== null) {
                $c = $this->academic->classInfo($input['classSectionId']) ?? throw new NotFoundProblem('ClassSection', $input['classSectionId']);
                if ($c->academicYearId !== $input['academicYearId']) {
                    throw new DomainProblem('year-mismatch', 'The class belongs to another academic year');
                }
            }
            if ($input['electiveGroupId'] !== null) {
                $g = ElectiveGroup::query()->find($input['electiveGroupId']) ?? throw new NotFoundProblem('ElectiveGroup', $input['electiveGroupId']);
                if ($g->academic_year_id !== $input['academicYearId']) {
                    throw new DomainProblem('year-mismatch', 'The group belongs to another academic year');
                }
                if ($g->subject_id !== $input['subjectId']) {
                    throw new DomainProblem('subject-mismatch', 'The group is for another subject');
                }
            }
            if ($input['validFrom']->lt($year->startsOn) || $input['validFrom']->gt($year->endsOn)) {
                throw new DomainProblem('outside-year', 'validFrom is outside the academic year');
            }
            if ($input['validTo'] instanceof CarbonImmutable && $input['validTo']->lt($input['validFrom'])) {
                throw new DomainProblem('invalid-dates', 'validTo must not be before validFrom');
            }
            if ($input['role'] === 'PRIMARY') {
                $same = TeachingAssignment::query()->where('subject_id', $input['subjectId'])
                    ->where($input['classSectionId'] !== null ? 'class_section_id' : 'elective_group_id', $input['classSectionId'] ?? $input['electiveGroupId'])->get();
                if ($same->contains(static fn (TeachingAssignment $a): bool => $a->role === 'PRIMARY' && $a->overlaps($input['validFrom'], $input['validTo']))) {
                    throw new ConflictProblem('primary-exists', 'This subject already has a primary teacher for the class in that period; use reassign');
                }
            }
            $a = TeachingAssignment::query()->create([
                'academic_year_id' => $input['academicYearId'], 'teacher_id' => $input['teacherId'], 'subject_id' => $input['subjectId'],
                'class_section_id' => $input['classSectionId'], 'elective_group_id' => $input['electiveGroupId'], 'role' => $input['role'],
                'valid_from' => $input['validFrom'], 'valid_to' => $input['validTo'],
            ]);
            $this->audit->record('curriculum.assignment.create', 'TeachingAssignment', $a->id, after: ['teacherId' => $a->teacher_id, 'subjectId' => $a->subject_id]);

            return $a;
        });
    }

    /** R4.3: closes the current row the day before `$effectiveFrom` and opens a row for the new teacher. */
    public function reassign(string $id, string $newTeacherId, CarbonImmutable $effectiveFrom): TeachingAssignment
    {
        return TenantDB::transaction(function () use ($id, $newTeacherId, $effectiveFrom): TeachingAssignment {
            $old = $this->load($id);
            if ($old->teacher_id === $newTeacherId) {
                throw new DomainProblem('same-teacher', 'The new teacher is the current teacher');
            }
            if ($old->valid_to instanceof CarbonImmutable && $effectiveFrom->gt($old->valid_to)) {
                throw new DomainProblem('after-end', 'effectiveFrom is after the assignment ends');
            }
            $teacher = $this->people->staff([$newTeacherId])[$newTeacherId] ?? throw new NotFoundProblem('Staff', $newTeacherId);
            $year = $this->academic->year($old->academic_year_id) ?? throw new NotFoundProblem('AcademicYear', $old->academic_year_id);
            if ($teacher->branchId !== $year->branchId) {
                throw new DomainProblem('branch-mismatch', 'The teacher works in another branch');
            }
            $endOfNew = $old->valid_to;
            $oldFrom = $old->valid_from;
            if (! $effectiveFrom->gt($old->valid_from)) {
                // The old teacher never taught: replace the row instead of keeping an empty period.
                $old->delete();
            } else {
                $old->valid_to = $effectiveFrom->subDay();
                $old->save();
            }
            $start = $effectiveFrom->lt($oldFrom) ? $oldFrom : $effectiveFrom;
            $a = TeachingAssignment::query()->create([
                'academic_year_id' => $old->academic_year_id, 'teacher_id' => $newTeacherId, 'subject_id' => $old->subject_id,
                'class_section_id' => $old->class_section_id, 'elective_group_id' => $old->elective_group_id, 'role' => $old->role,
                'valid_from' => $start, 'valid_to' => $endOfNew,
            ]);
            $this->audit->record('curriculum.assignment.reassign', 'TeachingAssignment', $a->id,
                ['assignmentId' => $old->id, 'teacherId' => $old->teacher_id], ['teacherId' => $newTeacherId, 'from' => $start->toDateString()]);

            return $a;
        });
    }

    public function load(string $id): TeachingAssignment
    {
        $a = TeachingAssignment::query()->find($id);
        if ($a === null || ! ($this->visibleFilter())($a)) {
            throw new NotFoundProblem('TeachingAssignment', $id);
        }

        return $a;
    }

    /** @return list<string> */
    public function rosterIds(string $id, CarbonImmutable $day): array
    {
        return $this->rosterOf($this->load($id), $day);
    }

    /** @return list<string> */
    public function rosterOf(TeachingAssignment $a, CarbonImmutable $day): array
    {
        if ($a->class_section_id !== null) {
            return $this->people->rosters([$a->class_section_id], $day)[$a->class_section_id] ?? [];
        }

        return array_values(array_map(
            static fn (ElectiveMember $m): string => $m->student_id,
            array_filter(ElectiveMember::query()->where('elective_group_id', $a->elective_group_id)->get()->all(), static fn (ElectiveMember $m): bool => $m->activeOn($day)),
        ));
    }

    /**
     * Display names of teachers, subjects and classes or groups.
     *
     * @param  list<TeachingAssignment>  $list
     * @return array{0: array<string, array<string, string>>, 1: array<string, array<string, string>>, 2: array<string, array<string, string>>}
     */
    public function names(array $list): array
    {
        $teachers = array_map(static fn (StaffInfo $s): array => $s->fullName, $this->people->staff(array_values(array_unique(array_map(static fn (TeachingAssignment $a): string => $a->teacher_id, $list)))));
        $subjects = array_map(static fn (SubjectInfo $s): array => $s->name, $this->academic->subjects(array_values(array_unique(array_map(static fn (TeachingAssignment $a): string => $a->subject_id, $list)))));
        $classIds = array_values(array_unique(array_filter(array_map(static fn (TeachingAssignment $a): ?string => $a->class_section_id, $list))));
        $groupIds = array_values(array_unique(array_filter(array_map(static fn (TeachingAssignment $a): ?string => $a->elective_group_id, $list))));
        $classes = array_map(static fn (ClassInfo $c): array => $c->name, $this->academic->classes($classIds));
        if ($groupIds !== []) {
            foreach (ElectiveGroup::query()->whereIn('id', $groupIds)->get() as $g) {
                $classes[$g->id] = $g->name;
            }
        }

        return [$teachers, $subjects, $classes];
    }

    // ---- elective groups (R4.2) ----

    /** @return list<array{0: ElectiveGroup, 1: list<string>}> */
    public function listGroups(?string $yearId): array
    {
        $q = ElectiveGroup::query()->orderBy('id');
        if ($yearId !== null) {
            $q->where('academic_year_id', $yearId);
        }
        $visible = $this->scope->branches();
        $groups = array_values(array_filter($q->get()->all(), fn (ElectiveGroup $g): bool => $visible === null || in_array($this->academic->year($g->academic_year_id)?->branchId, $visible, true)));
        $members = $this->electiveMembers(array_map(static fn (ElectiveGroup $g): string => $g->id, $groups), self::today());

        return array_map(static fn (ElectiveGroup $g): array => [$g, $members[$g->id] ?? []], $groups);
    }

    /**
     * @param  array<string, string>  $name
     * @param  list<string>  $studentIds
     * @return array{0: ElectiveGroup, 1: list<string>}
     */
    public function createGroup(string $yearId, string $subjectId, array $name, ?int $weeklyPeriods, array $studentIds): array
    {
        return TenantDB::transaction(function () use ($yearId, $subjectId, $name, $weeklyPeriods, $studentIds): array {
            $year = $this->academic->year($yearId) ?? throw new NotFoundProblem('AcademicYear', $yearId);
            $this->scope->requireBranch($year->branchId);
            if (! $this->academic->subject($subjectId) instanceof SubjectInfo) {
                throw new NotFoundProblem('Subject', $subjectId);
            }
            if (trim($name['ar'] ?? '') === '') {
                throw new DomainProblem('name-required', 'The Arabic name is required');
            }
            if ($weeklyPeriods !== null && ($weeklyPeriods < 0 || $weeklyPeriods > 60)) {
                throw new DomainProblem('invalid-periods', 'weeklyPeriods must be 0..60');
            }
            $ids = array_values(array_unique($studentIds));
            $classes = $this->people->currentClasses($ids);
            $infos = $this->academic->classes(array_values(array_unique(array_values($classes))));
            foreach ($ids as $sid) {
                $c = isset($classes[$sid]) ? ($infos[$classes[$sid]] ?? null) : null;
                if ($c === null) {
                    throw new DomainProblem('student-not-enrolled', "Student {$sid} is not enrolled");
                }
                if ($c->academicYearId !== $yearId) {
                    throw new DomainProblem('year-mismatch', "Student {$sid} is enrolled in another year");
                }
            }
            $g = ElectiveGroup::query()->create(['academic_year_id' => $yearId, 'subject_id' => $subjectId, 'name' => $name, 'weekly_periods' => $weeklyPeriods]);
            $today = self::today();
            $from = $today->lt($year->startsOn) ? $year->startsOn : ($today->gt($year->endsOn) ? $year->endsOn : $today);
            foreach ($ids as $sid) {
                ElectiveMember::query()->create(['elective_group_id' => $g->id, 'student_id' => $sid, 'valid_from' => $from]);
            }
            $this->audit->record('curriculum.elective-group.create', 'ElectiveGroup', $g->id, after: ['students' => count($ids)]);

            return [$g, $ids];
        });
    }

    /**
     * @param  list<string>  $groupIds
     * @return array<string, list<string>>
     */
    public function electiveMembers(array $groupIds, CarbonImmutable $day): array
    {
        if ($groupIds === []) {
            return [];
        }
        $out = [];
        foreach (ElectiveMember::query()->whereIn('elective_group_id', $groupIds)->orderBy('id')->get() as $m) {
            if ($m->activeOn($day)) {
                $out[$m->elective_group_id][] = $m->student_id;
            }
        }

        return $out;
    }

    // ---- TeachingScopeProvider ----

    public function classesOf(string $teacherId, CarbonImmutable $day): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (TeachingAssignment $a): ?string => $a->class_section_id, $this->activeOf($teacherId, $day)))));
    }

    public function electiveStudentsOf(string $teacherId, CarbonImmutable $day): array
    {
        $groupIds = array_values(array_unique(array_filter(array_map(static fn (TeachingAssignment $a): ?string => $a->elective_group_id, $this->activeOf($teacherId, $day)))));

        return array_values(array_unique(array_merge(...array_values($this->electiveMembers($groupIds, $day)))));
    }

    public function weeklyPeriodsOf(string $teacherId, CarbonImmutable $day): int
    {
        $active = $this->activeOf($teacherId, $day);
        $classes = $this->academic->classes(array_values(array_unique(array_filter(array_map(static fn (TeachingAssignment $a): ?string => $a->class_section_id, $active)))));
        $groupIds = array_values(array_unique(array_filter(array_map(static fn (TeachingAssignment $a): ?string => $a->elective_group_id, $active))));
        $groupPeriods = $groupIds === [] ? [] : ElectiveGroup::query()->whereIn('id', $groupIds)->pluck('weekly_periods', 'id')->all();
        $sum = 0;
        foreach ($active as $a) {
            if ($a->class_section_id !== null) {
                $c = $classes[$a->class_section_id] ?? null;
                $sum += $c === null ? 0 : ($this->academic->weeklyPeriods($c->gradeNodeId, $a->subject_id) ?? 0);
            } else {
                $sum += (int) ($groupPeriods[$a->elective_group_id] ?? 0);
            }
        }

        return $sum;
    }

    /** @return list<TeachingAssignment> */
    public function activeOf(?string $teacherId, CarbonImmutable $day): array
    {
        $q = TeachingAssignment::query()->orderBy('id');
        if ($teacherId !== null) {
            $q->where('teacher_id', $teacherId);
        }

        return array_values(self::activeOnQuery($q, $day)->get()->all());
    }

    /**
     * @template Q of Builder<TeachingAssignment>
     *
     * @param  Q  $q
     * @return Q
     */
    private static function activeOnQuery($q, CarbonImmutable $day)
    {
        $d = $day->toDateString();
        $q->where('valid_from', '<=', $d)->where(static fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $d));

        return $q;
    }

    /** Teachers see their own assignments; branch-limited roles see their branches; tenant roles see all. @return Closure(TeachingAssignment): bool */
    private function visibleFilter(): Closure
    {
        $s = $this->context->require()->scope;
        if ($s->kind === AccessScope::ASSIGNMENTS) {
            return static fn (TeachingAssignment $a): bool => $a->teacher_id === $s->teacherId;
        }
        if ($s->kind === AccessScope::SELF) {
            return static fn (TeachingAssignment $a): bool => $a->teacher_id === $s->personId;
        }
        $branches = $this->scope->branches();
        if ($branches === null) {
            return static fn (TeachingAssignment $a): bool => true;
        }
        $years = [];

        return function (TeachingAssignment $a) use ($branches, &$years): bool {
            $years[$a->academic_year_id] ??= $this->academic->year($a->academic_year_id)?->branchId;

            return in_array($years[$a->academic_year_id], $branches, true);
        };
    }
}
