<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Support;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Throwable;

/** Who sees which child (Kotlin `NurseryAccess`): their guardians, the staff of their classes, and the office of their branch. */
final readonly class NurseryAccess
{
    public function __construct(
        private PeopleApi $people,
        private AcademicApi $academic,
        private CurriculumApi $curriculum,
        private TenancyApi $tenancy,
        private TenantContext $context,
    ) {}

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public function zone(): string
    {
        $tenant = $this->context->tenantIdOrNull();
        $zone = $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->timeZone;
        try {
            return $zone === null ? 'Africa/Cairo' : (new \DateTimeZone($zone))->getName();
        } catch (Throwable) {
            return 'Africa/Cairo';
        }
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->now()->setTimezone($this->zone())->toDateString(), 'UTC');
    }

    public function isFamily(): bool
    {
        return in_array($this->scope()->kind, [AccessScope::CHILDREN, AccessScope::SELF], true);
    }

    public function sees(string $studentId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => $this->people->studentBranches([$studentId]) !== [],
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => in_array($this->people->studentBranches([$studentId])[$studentId] ?? null, $s->branchIds, true),
            AccessScope::ASSIGNMENTS => $s->teacherId !== null && in_array($this->people->currentClasses([$studentId])[$studentId] ?? null, $this->teacherClasses($s->teacherId), true),
            AccessScope::CHILDREN => in_array($studentId, $s->studentIds, true),
            AccessScope::SELF => $studentId === $s->personId,
            default => false,
        };
    }

    public function requireChild(string $studentId): void
    {
        if (! $this->sees($studentId)) {
            throw new NotFoundProblem('Student', $studentId);
        }
    }

    /**
     * Children of a class the caller may see.
     *
     * @return list<string>
     */
    public function classChildren(string $classId, CarbonImmutable $day): array
    {
        $branch = $this->academic->classInfo($classId)?->branchId;
        $s = $this->scope();
        $ok = match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => $branch !== null,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => $branch !== null && in_array($branch, $s->branchIds, true),
            AccessScope::ASSIGNMENTS => $s->teacherId !== null && in_array($classId, $this->teacherClasses($s->teacherId), true),
            default => false,
        };
        if (! $ok) {
            throw new NotFoundProblem('Class', $classId);
        }

        return $this->people->rosters([$classId], $day)[$classId] ?? [];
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

    /** @return list<string> */
    private function teacherClasses(string $staffId): array
    {
        $classes = array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId, $this->curriculum->activeAssignments($this->today(), $staffId)));

        return array_values(array_unique([...$classes, ...$this->academic->homeroomClasses($staffId)]));
    }

    private function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }
}
