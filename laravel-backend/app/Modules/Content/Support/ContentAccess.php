<?php

declare(strict_types=1);

namespace App\Modules\Content\Support;

use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Who the caller is for content and homework rules (Kotlin `ContentAccess`). */
final readonly class ContentAccess
{
    public function __construct(private PeopleApi $people, private TenancyApi $tenancy, private TenantContext $context) {}

    public function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }

    /** The staff record of the caller, when they are a teacher or another staff member. */
    public function callerTeacherId(): ?string
    {
        $s = $this->scope();
        if ($s->kind === AccessScope::ASSIGNMENTS) {
            return $s->teacherId;
        }
        $user = $this->context->require()->userId;

        return $user === null ? null : $this->people->staffByUser($user)?->id;
    }

    /**
     * Students the caller acts for (a student themself, a parent's children), or null for staff.
     *
     * @return list<string>|null
     */
    public function callerStudents(): ?array
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::SELF => $s->personId === null ? [] : [$s->personId],
            AccessScope::CHILDREN => $s->studentIds,
            default => null,
        };
    }

    public function isOffice(): bool
    {
        return in_array($this->scope()->kind, [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT], true);
    }

    /** Office callers: may they see records of $branchId and $subjectId? */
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

    /** The school's date today, at midnight UTC (the form other modules take days in). */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }
}
