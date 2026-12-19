<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\People\PeopleApi;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use stdClass;

/** Who may see and do what in tutoring (Kotlin `TutoringAccess`). */
final readonly class TutoringAccess
{
    public function __construct(private TenantContext $context, private PeopleApi $people) {}

    public function caller(): Caller
    {
        $s = $this->context->require()->scope;

        return match ($s->kind) {
            AccessScope::TENANT, AccessScope::PLATFORM => Caller::staff(null),
            AccessScope::BRANCHES, AccessScope::DEPARTMENT => Caller::staff($s->branchIds),
            AccessScope::ASSIGNMENTS => $s->teacherId === null ? Caller::learners([]) : Caller::teacher($s->teacherId),
            AccessScope::CHILDREN => Caller::learners($s->studentIds),
            AccessScope::SELF => Caller::learners($s->personId === null ? [] : [$s->personId]),
            default => Caller::learners([]),
        };
    }

    public function isStaff(): bool
    {
        return $this->caller()->isStaff();
    }

    /** 404 unless the caller is staff of `$branchId` (or tenant-wide). */
    public function requireStaffOf(string $branchId): void
    {
        if (! $this->caller()->coversBranch($branchId)) {
            throw new NotFoundProblem('Branch', $branchId);
        }
    }

    /** Whether the caller may see the bookings and roster of an offering. */
    public function seesOffering(string $branchId, string $teacherId): bool
    {
        $c = $this->caller();

        return match ($c->kind) {
            Caller::STAFF => $c->coversBranch($branchId),
            Caller::TEACHER => $c->staffId === $teacherId,
            default => false,
        };
    }

    /** The external learner with this id, if any. */
    public function external(string $id): ?ExternalLearner
    {
        $r = TenantDB::table('booking_external_learner')->where('id', $id)->whereNull('deleted_at')->first();

        return $r === null ? null : self::learner($r);
    }

    public static function learner(stdClass $r): ExternalLearner
    {
        $opt = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

        return new ExternalLearner(
            (string) $r->id, (string) $r->user_id, (string) $r->full_name, (string) $r->phone_e164, CarbonImmutable::parse(substr((string) $r->birth_date, 0, 10), 'UTC'),
            (string) $r->home_branch_id, $opt($r->guardian_phone), $opt($r->guardian_user_id), $opt($r->guardian_consent_id), $opt($r->guardian_challenge_id),
        );
    }

    /**
     * Resolves who a booking is for. Learners book for themselves (or a guardian for one of their children); staff of the
     * offering's branch book for any learner. 404 for a learner the caller cannot act for.
     *
     * @return array{0: string, 1: string} learner id and type (EXTERNAL or STUDENT)
     */
    public function learnerFor(?string $requested, string $offeringBranch): array
    {
        $c = $this->caller();
        if ($c->kind === Caller::LEARNERS) {
            $id = match (true) {
                $requested !== null && in_array($requested, $c->learners, true) => $requested,
                $requested === null && count($c->learners) === 1 => $c->learners[0],
                $requested === null => throw new DomainProblem('learner-required', 'Choose which child the booking is for'),
                default => throw new NotFoundProblem('Learner', $requested),
            };
        } elseif ($c->kind === Caller::STAFF) {
            $this->requireStaffOf($offeringBranch);
            $id = $requested ?? throw new DomainProblem('learner-required', 'Choose the learner');
        } else {
            throw new DomainProblem('learner-required', 'Teachers do not book seats');
        }
        if ($this->external($id) !== null) {
            return [$id, 'EXTERNAL'];
        }
        if (array_key_exists($id, $this->people->studentBranches([$id]))) {
            return [$id, 'STUDENT'];
        }
        throw new NotFoundProblem('Learner', $id);
    }

    /** @return list<string>|null the learners the caller acts for (null = any, for staff and teachers) */
    public function ownLearners(): ?array
    {
        $c = $this->caller();

        return $c->kind === Caller::LEARNERS ? $c->learners : null;
    }
}
