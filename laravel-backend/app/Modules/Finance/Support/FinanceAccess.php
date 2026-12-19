<?php

declare(strict_types=1);

namespace App\Modules\Finance\Support;

use App\Modules\Finance\Api\ExternalPayer;
use App\Modules\Finance\Api\ExternalPayers;
use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\ScopeResolver;

/** Who may see which student's money (Kotlin `FinanceAccess`, permission matrix §3): branch staff, guardians of their children only. */
final readonly class FinanceAccess
{
    /** @param iterable<ExternalPayers> $externals */
    public function __construct(private PeopleApi $people, private ScopeResolver $scope, private iterable $externals = []) {}

    /** Branch of `$studentId` (an enrolled student or an external payer); 404 when the caller's scope does not cover it. */
    public function requireStudent(string $studentId): string
    {
        $branch = $this->people->studentBranches([$studentId])[$studentId] ?? $this->external($studentId)->branchId ?? throw new NotFoundProblem('Student', $studentId);
        if (! $this->visible($studentId, $branch)) {
            throw new NotFoundProblem('Student', $studentId);
        }

        return $branch;
    }

    public function visible(string $studentId, string $branchId): bool
    {
        $f = $this->scope->students(static fn (string $teacher): array => []);
        if ($f->isNothing() || $f->classIds !== null) {
            return false;
        }

        return ($f->branchIds === null || in_array($branchId, $f->branchIds, true)) && ($f->studentIds === null || in_array($studentId, $f->studentIds, true));
    }

    /** The external payer with this id, if another module owns one. */
    public function external(string $id): ?ExternalPayer
    {
        foreach ($this->externals as $externals) {
            $found = $externals->find([$id])[$id] ?? null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Branch filter for lists (null = all branches); student-scoped callers (guardians) are filtered by {@see visible()}.
     *
     * @return list<string>|null
     */
    public function branches(): ?array
    {
        return $this->scope->branches();
    }

    public function requireBranch(string $branchId): void
    {
        $this->scope->requireBranch($branchId);
    }
}
