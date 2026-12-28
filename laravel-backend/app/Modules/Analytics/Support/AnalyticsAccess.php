<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Support;

use App\Modules\Academic\AcademicApi;
use App\Modules\Analytics\AnalyticsCalendar;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;

/** Who may see which student's, class's and teacher's analytics (docs/02-permission-matrix.md §3). Hidden = 404. */
final readonly class AnalyticsAccess
{
    public function __construct(
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private AcademicApi $academic,
        private AnalyticsCalendar $calendar,
        private TenantContext $context,
    ) {}

    public function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }

    public function wide(): bool
    {
        return in_array($this->scope()->kind, [AccessScope::TENANT, AccessScope::PLATFORM], true);
    }

    /** @return list<string> */
    public function teacherClasses(string $teacherId): array
    {
        $ids = [];
        foreach ($this->curriculum->activeAssignments($this->calendar->today(), $teacherId) as $a) {
            if ($a->classSectionId !== null) {
                $ids[] = $a->classSectionId;
            }
        }

        return array_values(array_unique([...$ids, ...$this->academic->homeroomClasses($teacherId)]));
    }

    /** @return list<string> class sections and elective groups the teacher teaches today */
    public function teacherGroups(string $teacherId): array
    {
        $ids = [];
        foreach ($this->curriculum->activeAssignments($this->calendar->today(), $teacherId) as $a) {
            array_push($ids, ...array_values(array_filter([$a->classSectionId, $a->electiveGroupId], is_string(...))));
        }

        return array_values(array_unique([...$ids, ...$this->academic->homeroomClasses($teacherId)]));
    }

    /** The caller's own student file, when the caller is a student. */
    public function ownStudent(): ?string
    {
        return $this->scope()->kind === AccessScope::SELF ? $this->scope()->personId : null;
    }

    public function canSeeStudent(string $studentId): bool
    {
        return $this->visibleStudents([$studentId]) !== [];
    }

    public function requireStudent(string $studentId): void
    {
        if (! $this->canSeeStudent($studentId)) {
            throw new NotFoundProblem('Student', $studentId);
        }
    }

    /**
     * Students of `$ids` the caller may see.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function visibleStudents(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => $ids,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => array_map(strval(...), array_keys(array_filter(
                $this->people->studentBranches($ids), static fn (mixed $b): bool => in_array((string) $b, $s->branchIds, true)))),
            AccessScope::ASSIGNMENTS => $s->teacherId === null ? [] : (function () use ($ids, $s): array {
                $mine = $this->teacherClasses((string) $s->teacherId);

                return array_map(strval(...), array_keys(array_filter($this->people->currentClasses($ids), static fn (string $c): bool => in_array($c, $mine, true))));
            })(),
            AccessScope::CHILDREN => array_values(array_intersect($ids, $s->studentIds)),
            AccessScope::SELF => array_values(array_filter($ids, static fn (string $id): bool => $id === $s->personId)),
            default => [],
        };
    }

    public function requireClass(string $classId): void
    {
        $cls = $this->academic->classInfo($classId) ?? throw new NotFoundProblem('ClassSection', $classId);
        $s = $this->scope();
        $ok = match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => in_array($cls->branchId, $s->branchIds, true),
            AccessScope::ASSIGNMENTS => $s->teacherId !== null && in_array($classId, $this->teacherClasses($s->teacherId), true),
            default => false,
        };
        if (! $ok) {
            throw new NotFoundProblem('ClassSection', $classId);
        }
    }

    /** A teacher's own evaluation, or a teacher in the supervisor's or manager's branches. */
    public function requireTeacher(string $teacherId): void
    {
        $staff = $this->people->staff([$teacherId])[$teacherId] ?? throw new NotFoundProblem('Staff', $teacherId);
        $s = $this->scope();
        $ok = match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => in_array($staff->branchId, $s->branchIds, true),
            AccessScope::ASSIGNMENTS => $s->teacherId === $teacherId,
            default => false,
        };
        if (! $ok) {
            throw new NotFoundProblem('Staff', $teacherId);
        }
    }

    /** @return list<string>|null branch filter for group queries (null = all); teachers are limited to their groups by {@see groupFilter()} */
    public function branchFilter(): ?array
    {
        $s = $this->scope();

        return in_array($s->kind, [AccessScope::BRANCHES, AccessScope::DEPARTMENT], true) ? $s->branchIds : null;
    }

    /** @return list<string>|null */
    public function groupFilter(): ?array
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::ASSIGNMENTS => $s->teacherId === null ? [] : $this->teacherGroups($s->teacherId),
            AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT => null,
            default => [],
        };
    }

    public function requireSubject(string $subjectId): void
    {
        $s = $this->scope();
        if ($s->kind === AccessScope::DEPARTMENT && ! in_array($subjectId, $s->subjectIds, true)) {
            throw new NotFoundProblem('Subject', $subjectId);
        }
    }
}
