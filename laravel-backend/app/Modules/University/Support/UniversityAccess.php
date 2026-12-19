<?php

declare(strict_types=1);

namespace App\Modules\University\Support;

use App\Modules\Academic\AcademicApi;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;

/** Who works on what in university mode (Kotlin `UniversityAccess`). */
final readonly class UniversityAccess
{
    public function __construct(private PeopleApi $people, private AcademicApi $academic, private TenantContext $context) {}

    /** Offices work inside their branches; everyone else may not change the catalogue. */
    public function requireBranch(string $branchId): void
    {
        $s = $this->scope();
        $ok = match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => in_array($branchId, $s->branchIds, true),
            default => false,
        };
        if (! $ok) {
            throw new NotFoundProblem('Branch', $branchId);
        }
    }

    public function isOffice(): bool
    {
        return in_array($this->scope()->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT], true);
    }

    public function self(): ?string
    {
        $s = $this->scope();

        return $s->kind === AccessScope::SELF ? $s->personId : null;
    }

    public function teacher(): ?string
    {
        $s = $this->scope();

        return $s->kind === AccessScope::ASSIGNMENTS ? $s->teacherId : null;
    }

    /** @return list<string>|null the children of a guardian, or null for anyone else */
    public function children(): ?array
    {
        $s = $this->scope();

        return $s->kind === AccessScope::CHILDREN ? $s->studentIds : null;
    }

    public function sees(string $studentId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => $this->people->studentBranches([$studentId]) !== [],
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => in_array($this->people->studentBranches([$studentId])[$studentId] ?? null, $s->branchIds, true),
            AccessScope::CHILDREN => in_array($studentId, $s->studentIds, true),
            AccessScope::SELF => $studentId === $s->personId,
            default => false,
        };
    }

    public function requireStudent(string $studentId): void
    {
        if (! $this->sees($studentId)) {
            throw new NotFoundProblem('Student', $studentId);
        }
    }

    public function departmentBranch(string $nodeId): string
    {
        return $this->academic->gradeNode($nodeId)->branchId ?? throw new NotFoundProblem('StructureNode', $nodeId);
    }

    private function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }
}
