<?php

declare(strict_types=1);

namespace App\Modules\People\Api;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\ClassInfo;
use App\Modules\Identity\Api\ScopeDataProvider;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;

/**
 * The scope rules the add-ons share (Kotlin `AddonAccess`, docs/02-permission-matrix.md row M34): which students and branches
 * the caller reaches, and who the caller is among the staff.
 */
final readonly class StudentAccess
{
    public function __construct(
        private PeopleApi $people,
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private ScopeDataProvider $scopeData,
        private ScopeResolver $resolver,
        private TenantClock $clock,
        private TenantContext $context,
    ) {}

    public function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }

    /**
     * The students a family member speaks for (a guardian's children, or the student), or null for staff.
     *
     * @return list<string>|null
     */
    public function family(): ?array
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::CHILDREN => $s->studentIds,
            AccessScope::SELF => $s->personId === null ? [] : [$s->personId],
            default => null,
        };
    }

    public function sees(string $studentId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => $this->people->studentBranches([$studentId]) !== [],
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => in_array($this->people->studentBranches([$studentId])[$studentId] ?? null, $s->branchIds, true),
            AccessScope::ASSIGNMENTS => $s->teacherId !== null
                && in_array($this->people->currentClasses([$studentId])[$studentId] ?? null, $this->teacherClasses($s->teacherId), true),
            AccessScope::CHILDREN => in_array($studentId, $s->studentIds, true),
            AccessScope::SELF => $studentId === $s->personId,
            default => false,
        };
    }

    /** The student's branch; 404 when the caller may not see the student. */
    public function requireStudent(string $studentId): string
    {
        if (! $this->sees($studentId)) {
            throw new NotFoundProblem('Student', $studentId);
        }

        return $this->people->studentBranches([$studentId])[$studentId] ?? throw new NotFoundProblem('Student', $studentId);
    }

    /** The caller's own staff record, if any. */
    public function staffId(): ?string
    {
        $s = $this->scope();
        if ($s->kind === AccessScope::ASSIGNMENTS && $s->teacherId !== null) {
            return $s->teacherId;
        }
        $user = $this->context->require()->userId;

        return $user === null ? null : $this->people->staffByUser($user)?->id;
    }

    /** Whether a row of `$branchId` is visible to the calling staff member (teachers: their own branch). */
    public function inBranch(string $branchId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => in_array($branchId, $s->branchIds, true),
            AccessScope::ASSIGNMENTS => $s->teacherId !== null && ($this->people->staff([$s->teacherId])[$s->teacherId] ?? null)?->branchId === $branchId,
            default => false,
        };
    }

    /** The branch a new record belongs to: the one given, or the only one the caller has. */
    public function branch(?string $requested): string
    {
        $allowed = array_values(array_filter($this->tenancy->branchIds(), $this->inBranch(...)));
        if ($requested !== null) {
            return in_array($requested, $allowed, true) ? $requested : throw new NotFoundProblem('Branch', $requested);
        }

        return count($allowed) === 1 ? $allowed[0] : throw new DomainProblem('branch-required', 'Choose the branch');
    }

    /** 404 when the branch is outside a branch-limited scope. */
    public function requireBranch(string $branchId): void
    {
        $this->resolver->requireBranch($branchId);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, string|null>>
     */
    public function names(array $ids): array
    {
        $out = [];
        foreach ($this->people->studentSummaries(array_values(array_unique($ids))) as $s) {
            $out[$s->id] = $s->fullName;
        }

        return $out;
    }

    /** @param  list<string>  $classIds */
    public function requireClasses(string $branchId, array $classIds): void
    {
        $known = $this->academic->classes($classIds);
        foreach ($classIds as $c) {
            if (($known[$c] ?? null)?->branchId !== $branchId) {
                throw new NotFoundProblem('Class', $c);
            }
        }
    }

    /**
     * Students of the classes, or of every class of the branch's active year.
     *
     * @param  list<string>  $classIds
     * @return list<string>
     */
    public function studentsOf(string $branchId, array $classIds): array
    {
        if ($classIds === []) {
            $year = $this->academic->activeYear($branchId);
            $classIds = $year === null ? [] : array_map(static fn (ClassInfo $c): string => $c->id, $this->academic->classesOfYear($year->id));
        }
        if ($classIds === []) {
            return [];
        }

        return array_values(array_unique(array_merge(...array_values($this->people->rosters($classIds, $this->clock->today())))));
    }

    /** @return list<string> */
    private function teacherClasses(string $staffId): array
    {
        return array_values(array_unique([...$this->scopeData->teacherClasses($staffId), ...$this->academic->homeroomClasses($staffId)]));
    }
}
