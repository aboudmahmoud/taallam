<?php

declare(strict_types=1);

namespace App\Modules\People\Students;

use App\Modules\Academic\AcademicApi;
use App\Modules\People\Api\TeachingScopeProvider;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Kotlin `StudentScopes`: the caller's {@see StudentScope} from the request's access scope. */
final readonly class StudentScopes
{
    public function __construct(private TenantContext $context, private AcademicApi $academic) {}

    public function current(): StudentScope
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => new StudentScope(StudentScope::ALL),
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => new StudentScope(StudentScope::BRANCHES, branchIds: $s->branchIds),
            AccessScope::CHILDREN => new StudentScope(StudentScope::STUDENTS, studentIds: $s->studentIds),
            AccessScope::SELF => $s->personId === null ? new StudentScope(StudentScope::NOTHING) : new StudentScope(StudentScope::STUDENTS, studentIds: [$s->personId]),
            AccessScope::ASSIGNMENTS => $this->teaching($s->teacherId),
            default => new StudentScope(StudentScope::NOTHING),
        };
    }

    /**
     * Branch-level visibility only (ID-card scanning, gate checks).
     *
     * @return list<string>|null
     */
    public function branchesOnly(): ?array
    {
        $s = $this->context->require()->scope;

        return in_array($s->kind, [AccessScope::BRANCHES, AccessScope::DEPARTMENT], true) ? $s->branchIds : null;
    }

    private function teaching(?string $teacherId): StudentScope
    {
        if ($teacherId === null) {
            return new StudentScope(StudentScope::NOTHING);
        }
        // The class a teacher looks after is theirs too: a nursery has no teaching assignments at all.
        $homeroom = $this->academic->homeroomClasses($teacherId);
        if (! app()->bound(TeachingScopeProvider::class)) {
            return new StudentScope(StudentScope::TEACHING, classIds: $homeroom);
        }
        $provider = resolve(TeachingScopeProvider::class);
        $today = CarbonImmutable::now('UTC')->startOfDay();

        return new StudentScope(StudentScope::TEACHING, studentIds: $provider->electiveStudentsOf($teacherId, $today), classIds: array_values(array_unique([...$provider->classesOf($teacherId, $today), ...$homeroom])));
    }
}
