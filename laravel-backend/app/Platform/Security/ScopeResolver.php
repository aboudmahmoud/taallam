<?php

declare(strict_types=1);

namespace App\Platform\Security;

use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Closure;

/**
 * Turns the data scope of the active role assignment (docs/02-permission-matrix.md §3) into
 * filters (Kotlin `DataScope`). List queries apply them explicitly. Scopes that depend on
 * module data (a teacher's classes) are resolved by the module through a callback.
 */
final readonly class ScopeResolver
{
    public function __construct(private TenantContext $context) {}

    /**
     * Student-centric filter for the current request.
     *
     * @param  Closure(string): list<string>  $teacherClasses  teacher id => class ids
     */
    public function students(Closure $teacherClasses): ScopeFilter
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => ScopeFilter::all(),
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => new ScopeFilter($s->branchIds, null, null),
            AccessScope::ASSIGNMENTS => new ScopeFilter(null, null, $s->teacherId === null ? [] : $teacherClasses($s->teacherId)),
            AccessScope::CHILDREN => new ScopeFilter(null, $s->studentIds, null),
            AccessScope::SELF => new ScopeFilter(null, $s->personId === null ? [] : [$s->personId], null),
            default => ScopeFilter::none(),
        };
    }

    /**
     * Branch-centric filter (staff, classes, admissions): null when not limited to branches.
     *
     * @return list<string>|null
     */
    public function branches(): ?array
    {
        $s = $this->context->require()->scope;

        return in_array($s->kind, [AccessScope::BRANCHES, AccessScope::DEPARTMENT], true) ? $s->branchIds : null;
    }

    /** 404 (never revealing existence) when `$branchId` is outside a branch-limited scope. */
    public function requireBranch(string $branchId): void
    {
        $allowed = $this->branches();
        if ($allowed !== null && ! in_array($branchId, $allowed, true)) {
            throw new NotFoundProblem('Branch', $branchId);
        }
    }
}
