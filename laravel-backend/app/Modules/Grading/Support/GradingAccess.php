<?php

declare(strict_types=1);

namespace App\Modules\Grading\Support;

use App\Modules\Academic\AcademicApi;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Grading\Models\GradedAssessment;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Who the caller is for grading rules (Kotlin `GradingAccess`): data scope, the teacher behind an assignment, the students a learner acts for. */
final readonly class GradingAccess
{
    public function __construct(
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private AcademicApi $academic,
        private TenancyApi $tenancy,
        private TenantContext $context,
    ) {}

    public function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }

    public function userId(): string
    {
        return $this->context->require()->requireUser();
    }

    public function staffId(): ?string
    {
        $s = $this->scope();

        return $s->kind === AccessScope::ASSIGNMENTS ? $s->teacherId : $this->people->staffByUser($this->userId())?->id;
    }

    public function isTeacher(): bool
    {
        return $this->scope()->kind === AccessScope::ASSIGNMENTS;
    }

    /** Supervisors and office staff (not teachers, not learners) review and approve. */
    public function isReviewer(): bool
    {
        return in_array($this->scope()->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT], true);
    }

    /** Publishing is for school administration (branch or whole institution), not a department. */
    public function isPublisher(): bool
    {
        return in_array($this->scope()->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES], true);
    }

    /**
     * Students the caller acts for (a student themself, a parent's children); null for staff.
     *
     * @return list<string>|null
     */
    public function learnerStudents(): ?array
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::SELF => $s->personId === null ? [] : [$s->personId],
            AccessScope::CHILDREN => $s->studentIds,
            default => null,
        };
    }

    public function officeSees(string $branchId, ?string $subjectId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES => in_array($branchId, $s->branchIds, true),
            AccessScope::DEPARTMENT => in_array($branchId, $s->branchIds, true) && ($subjectId === null || in_array($subjectId, $s->subjectIds, true)),
            default => false,
        };
    }

    /** Staff who may see an assessment's marks: its teacher, or office staff whose scope covers it. */
    public function seesAssessment(GradedAssessment $a): bool
    {
        $s = $this->scope();
        if ($s->kind === AccessScope::ASSIGNMENTS) {
            return $this->curriculum->assignment($a->teaching_assignment_id)?->teacherId === $s->teacherId;
        }

        return $this->officeSees($a->branch_id, $a->subject_id);
    }

    /**
     * Groups (classes or elective groups) and subjects a teacher teaches today, as "group|subject" keys.
     *
     * @return list<string>
     */
    public function teacherGroups(): array
    {
        $s = $this->scope();
        if ($s->kind !== AccessScope::ASSIGNMENTS || $s->teacherId === null) {
            return [];
        }
        $out = [];
        foreach ($this->curriculum->activeAssignments($this->today(), $s->teacherId) as $a) {
            $group = $a->classSectionId ?? $a->electiveGroupId;
            if ($group !== null) {
                $out[] = $group.'|'.$a->subjectId;
            }
        }

        return array_values(array_unique($out));
    }

    public function branchOfGroup(string $groupId): ?string
    {
        $class = $this->academic->classInfo($groupId);
        if ($class !== null) {
            return $class->branchId;
        }
        $elective = $this->curriculum->electiveGroups([$groupId])[$groupId] ?? null;

        return $elective === null ? null : $this->academic->year($elective->academicYearId)?->branchId;
    }

    public function zone(): string
    {
        $tenant = $this->context->tenantIdOrNull();
        $tz = $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->timeZone;

        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Africa/Cairo';
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /** The school's date today, at midnight UTC. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }
}
