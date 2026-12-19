<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Support;

use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Who the caller is for question bank and exam rules (Kotlin `AssessmentAccess`, M11–M13). */
final class AssessmentAccess
{
    /** @var list<string>|null */
    private ?array $subjects = null;

    private ?string $subjectsFor = null;

    public function __construct(
        private readonly PeopleApi $people,
        private readonly CurriculumApi $curriculum,
        private readonly TenancyApi $tenancy,
        private readonly TenantContext $context,
    ) {}

    public function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }

    public function userId(): string
    {
        return $this->context->require()->requireUser();
    }

    /** The caller's staff record id, if they are staff. */
    public function staffId(): ?string
    {
        $s = $this->scope();
        if ($s->kind === AccessScope::ASSIGNMENTS) {
            return $s->teacherId;
        }

        return $this->people->staffByUser($this->userId())?->id;
    }

    /**
     * Subjects a teacher teaches today; null for other scopes (no subject limit by assignment).
     *
     * @return list<string>|null
     */
    public function teacherSubjects(): ?array
    {
        $s = $this->scope();
        if ($s->kind !== AccessScope::ASSIGNMENTS) {
            return null;
        }
        $key = ($s->teacherId ?? '').'|'.$this->today()->toDateString();
        if ($this->subjectsFor !== $key) {
            $this->subjects = $s->teacherId === null ? [] : array_values(array_unique(array_map(
                static fn (AssignmentInfo $a): string => $a->subjectId, $this->curriculum->activeAssignments($this->today(), $s->teacherId),
            )));
            $this->subjectsFor = $key;
        }

        return $this->subjects;
    }

    /** Branch of the calling staff member (where a teacher's exams belong). */
    public function staffBranch(): ?string
    {
        $id = $this->staffId();

        return $id === null ? null : ($this->people->staff([$id])[$id] ?? null)?->branchId;
    }

    /** May the caller see bank questions of the subject beyond their own? */
    public function seesSubject(string $subjectId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES => true,
            AccessScope::DEPARTMENT => in_array($subjectId, $s->subjectIds, true),
            AccessScope::ASSIGNMENTS => in_array($subjectId, $this->teacherSubjects() ?? [], true),
            default => false,
        };
    }

    /** Office scopes: may they see exams of the branch and subject? */
    public function officeSees(string $branchId, string $subjectId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES => in_array($branchId, $s->branchIds, true),
            AccessScope::DEPARTMENT => in_array($branchId, $s->branchIds, true) && in_array($subjectId, $s->subjectIds, true),
            default => false,
        };
    }

    public function isTeacher(): bool
    {
        return $this->scope()->kind === AccessScope::ASSIGNMENTS;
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
