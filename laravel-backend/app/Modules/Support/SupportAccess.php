<?php

declare(strict_types=1);

namespace App\Modules\Support;

use App\Modules\Curriculum\Api\AssignmentInfo;
use App\Modules\Curriculum\CurriculumApi;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Who the caller is for M10 rules (Kotlin `SupportAccess`): the office (by branch), a teacher (by their staff record) or a student/parent. */
final readonly class SupportAccess
{
    private const array OFFICE = [AccessScope::TENANT, AccessScope::PLATFORM, AccessScope::BRANCHES, AccessScope::DEPARTMENT];

    public function __construct(
        private PeopleApi $people,
        private CurriculumApi $curriculum,
        private IdentityApi $identity,
        private TenancyApi $tenancy,
        private NotificationApi $notifications,
        private TenantContext $context,
    ) {}

    public function scope(): AccessScope
    {
        return $this->context->require()->scope;
    }

    public function me(): string
    {
        return $this->context->require()->requireUser();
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

    /** The caller's staff record id (teachers and other staff), or null. */
    public function callerStaffId(): ?string
    {
        $s = $this->scope();

        return $s->kind === AccessScope::ASSIGNMENTS ? $s->teacherId : $this->people->staffByUser($this->me())?->id;
    }

    public function isOffice(): bool
    {
        return in_array($this->scope()->kind, self::OFFICE, true);
    }

    /** Office callers: may they see records of $branchId? */
    public function officeSees(?string $branchId): bool
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => true,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => $branchId !== null && in_array($branchId, $s->branchIds, true),
            default => false,
        };
    }

    /**
     * Branches an office caller covers, or null for the whole school; empty for non-office callers.
     *
     * @return list<string>|null
     */
    public function officeBranches(): ?array
    {
        $s = $this->scope();

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => null,
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => $s->branchIds,
            default => [],
        };
    }

    /**
     * Students in the classes and elective groups a teacher teaches today.
     *
     * @return list<string>
     */
    public function teacherStudents(string $staffId): array
    {
        $day = $this->today();
        $mine = $this->curriculum->activeAssignments($day, $staffId);
        $classes = array_values(array_unique(array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->classSectionId, $mine))));
        $electives = array_values(array_unique(array_filter(array_map(static fn (AssignmentInfo $a): ?string => $a->electiveGroupId, $mine))));
        $out = [];
        foreach ([...array_values($this->people->rosters($classes, $day)), ...array_values($this->curriculum->electiveMembers($electives, $day))] as $ids) {
            foreach ($ids as $id) {
                $out[$id] = true;
            }
        }

        return array_map(strval(...), array_keys($out));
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

    /** Today in the institution's time zone, as a UTC midnight date. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function names(array $userIds): array
    {
        $out = [];
        foreach ($this->identity->chatIdentities(array_values(array_unique($userIds))) as $id => $who) {
            $out[(string) $id] = $who->displayName;
        }

        return $out;
    }

    /**
     * Everyone who should hear about a student: the student's own accounts and the guardians' accounts.
     *
     * @return list<string>
     */
    public function studentAndGuardians(string $studentId): array
    {
        $out = [];
        foreach ([...array_values($this->identity->usersOfPersons([$studentId])), ...array_values($this->people->guardianUsers([$studentId]))] as $users) {
            foreach ($users as $u) {
                $out[$u] = true;
            }
        }

        return array_map(strval(...), array_keys($out));
    }

    /**
     * @param  list<string>  $users
     * @param  array<string, string>  $vars
     */
    public function notify(array $users, string $event, array $vars, string $dedup, string $link): void
    {
        $this->send(array_values(array_diff(array_unique($users), [$this->me()])), $event, $vars, $dedup, $link);
    }

    /**
     * As {@see self::notify()}, for scheduled work with no current user.
     *
     * @param  list<string>  $users
     * @param  array<string, string>  $vars
     */
    public function notifySystem(array $users, string $event, array $vars, string $dedup, string $link): void
    {
        $this->send(array_values(array_unique($users)), $event, $vars, $dedup, $link);
    }

    /**
     * @param  list<string>  $to
     * @param  array<string, string>  $vars
     */
    private function send(array $to, string $event, array $vars, string $dedup, string $link): void
    {
        if ($to !== []) {
            $this->notifications->notify(new NotificationRequest($to, $event, NotificationCategory::Support, $vars, $dedup, $link));
        }
    }
}
