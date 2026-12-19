<?php

declare(strict_types=1);

namespace App\Modules\Support\Plans;

use App\Modules\Identity\IdentityApi;
use App\Modules\People\PeopleApi;
use App\Modules\Support\SupportAccess;
use App\Modules\Support\Tickets\SupportSweeps;
use App\Modules\Support\Tickets\TicketService;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use App\Platform\Versioning\Versioning;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use stdClass;

/**
 * Individual improvement plans (R10.4, Kotlin `ImprovementPlanService`): goals per subject with a measure, follow-up dates
 * and a status; an owner who reviews the plan on its review date (reminded by {@see SupportSweeps});
 * parents and the student see a plan only when it is marked visible to them, and are told when such a plan is created or
 * changes.
 *
 * @phpstan-type FollowUp array{dueOn: string, doneOn: string|null, note: string|null}
 * @phpstan-type Goal array{id: string|null, subjectId: string|null, description: array{ar: string, en: string|null}, measure: string|null, status: string, followUps: list<FollowUp>}
 * @phpstan-type Plan array{studentId: string, ownerId: string|null, status: string, startsOn: CarbonImmutable, reviewsOn: CarbonImmutable, parentVisible: bool, goals: list<Goal>}
 */
final readonly class ImprovementPlanService
{
    public function __construct(
        private SupportAccess $access,
        private PeopleApi $people,
        private IdentityApi $identity,
        private AuditTrail $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(?string $studentId): array
    {
        return TenantDB::transaction(function () use ($studentId): array {
            $q = TenantDB::table('support_improvement_plan');
            $rows = $studentId !== null
                ? $q->where('student_id', $studentId)->latest('starts_on')->orderByDesc('id')->get()
                : $q->latest('updated_at')->orderByDesc('id')->limit(500)->get();

            return $this->named(array_values(array_filter(array_values($rows->all()), $this->canSee(...))));
        });
    }

    /**
     * @param  Plan  $p
     * @return array<string, mixed>
     */
    public function create(array $p): array
    {
        return TenantDB::transaction(function () use ($p): array {
            if ($this->access->callerStudents() !== null) {
                throw new ForbiddenProblem('staff-only', 'Plans are written by staff');
            }
            $branch = $this->people->studentBranches([$p['studentId']])[$p['studentId']] ?? throw new NotFoundProblem('Student', $p['studentId']);
            if (! $this->coversStudent($p['studentId'], $branch)) {
                throw new NotFoundProblem('Student', $p['studentId']);
            }
            $me = $this->access->me();
            $owner = $p['ownerId'] ?? $me;
            $this->checkOwner($owner);
            $goals = self::validate($p);
            $id = (string) Str::uuid7();
            $now = Instant::toDb($this->access->now());
            TenantDB::insert('support_improvement_plan', [
                'id' => $id, 'branch_id' => $branch, 'student_id' => $p['studentId'], 'owner_id' => $owner, 'status' => 'ACTIVE',
                'starts_on' => $p['startsOn']->toDateString(), 'reviews_on' => $p['reviewsOn']->toDateString(), 'parent_visible' => $p['parentVisible'],
                'goals' => self::encode($goals), 'created_at' => $now, 'created_by' => $me, 'updated_at' => $now, 'updated_by' => $me,
            ]);
            $this->audit->record('support.plan.create', 'ImprovementPlan', $id, null, ['studentId' => $p['studentId'], 'goals' => count($goals), 'parentVisible' => $p['parentVisible']]);
            if ($p['parentVisible']) {
                $this->access->notify($this->access->studentAndGuardians($p['studentId']), 'support.plan-updated', [], "plan:{$id}:0", "/support/plans/{$id}");
            }
            if ($owner !== $me) {
                $this->access->notify([$owner], 'support.plan-assigned', [], "plan-owner:{$id}:{$owner}", "/support/plans/{$id}");
            }

            return $this->get($id);
        });
    }

    /**
     * @param  Plan  $p
     * @return array<string, mixed>
     */
    public function update(string $id, array $p, ?int $expected): array
    {
        return TenantDB::transaction(function () use ($id, $p, $expected): array {
            $current = TenantDB::table('support_improvement_plan')->where('id', $id)->lockForUpdate()->first();
            if (! $current instanceof stdClass || ! $this->canSee($current)) {
                throw new NotFoundProblem('ImprovementPlan', $id);
            }
            Versioning::check((int) $current->version, $expected);
            $student = (string) $current->student_id;
            $branch = $this->people->studentBranches([$student])[$student] ?? null;
            $me = $this->access->me();
            if ($current->owner_id !== $me && ! $this->access->officeSees($branch)) {
                throw new ForbiddenProblem('not-plan-owner', "Only the plan's owner or the office changes it");
            }
            if ($p['studentId'] !== $student) {
                throw new DomainProblem('student-fixed', 'A plan stays with its student');
            }
            if (! in_array($p['status'], ['ACTIVE', 'COMPLETED', 'CANCELLED'], true)) {
                throw new DomainProblem('invalid-status', 'Unknown status');
            }
            $owner = $p['ownerId'] ?? (string) $current->owner_id;
            if ($owner !== $current->owner_id) {
                $this->checkOwner($owner);
            }
            $goals = self::validate($p);
            $reviews = $p['reviewsOn']->toDateString();
            TenantDB::table('support_improvement_plan')->where('id', $id)->update([
                'owner_id' => $owner, 'status' => $p['status'], 'starts_on' => $p['startsOn']->toDateString(), 'reviews_on' => $reviews,
                'parent_visible' => $p['parentVisible'], 'goals' => self::encode($goals),
                ...($reviews !== (string) $current->reviews_on ? ['review_notified_on' => null] : []),
                'version' => (int) $current->version + 1, 'updated_at' => Instant::toDb($this->access->now()), 'updated_by' => $me,
            ]);
            $before = self::decode((string) $current->goals);
            $this->audit->record('support.plan.update', 'ImprovementPlan', $id,
                ['status' => $current->status, 'goals' => count($before), 'parentVisible' => (bool) $current->parent_visible],
                ['status' => $p['status'], 'goals' => count($goals), 'parentVisible' => $p['parentVisible']]);
            if ($p['parentVisible']) {
                $this->access->notify($this->access->studentAndGuardians($student), 'support.plan-updated', [], "plan:{$id}:".((int) $current->version + 1), "/support/plans/{$id}");
            }
            if ($owner !== $current->owner_id) {
                $this->access->notify([$owner], 'support.plan-assigned', [], "plan-owner:{$id}:{$owner}", "/support/plans/{$id}");
            }

            return $this->get($id);
        });
    }

    /** @return array<string, mixed> */
    private function get(string $id): array
    {
        return $this->named([TenantDB::table('support_improvement_plan')->where('id', $id)->first() ?? throw new NotFoundProblem('ImprovementPlan', $id)])[0];
    }

    /**
     * @param  Plan  $p
     * @return list<Goal>
     */
    private static function validate(array $p): array
    {
        if ($p['reviewsOn']->lt($p['startsOn'])) {
            throw new DomainProblem('invalid-dates', 'The review date comes after the start');
        }
        if ($p['goals'] === []) {
            throw new DomainProblem('goals-required', 'Add at least one goal');
        }
        if (count($p['goals']) > 20) {
            throw new DomainProblem('too-many-goals', 'At most 20 goals');
        }
        $out = [];
        foreach ($p['goals'] as $i => $g) {
            if (trim($g['description']['ar']) === '') {
                throw new DomainProblem('goal-description-required', 'Describe goal '.($i + 1), ['goal' => $i]);
            }
            if (! in_array($g['status'], ['OPEN', 'MET', 'NOT_MET'], true)) {
                throw new DomainProblem('invalid-goal-status', 'Unknown goal status', ['goal' => $i]);
            }
            if (count($g['followUps']) > 50) {
                throw new DomainProblem('too-many-follow-ups', 'At most 50 follow-ups per goal', ['goal' => $i]);
            }
            $followUps = array_map(static fn (array $f): array => [...$f, 'note' => $f['note'] === null ? null : mb_substr(trim($f['note']), 0, 1000)], $g['followUps']);
            usort($followUps, static fn (array $a, array $b): int => strcmp($a['dueOn'], $b['dueOn']));
            $out[] = [...$g, 'id' => $g['id'] ?? (string) Str::uuid7(), 'measure' => $g['measure'] === null ? null : mb_substr(trim($g['measure']), 0, 500), 'followUps' => $followUps];
        }

        return $out;
    }

    private function checkOwner(string $owner): void
    {
        $who = $this->identity->chatIdentities([$owner])[$owner] ?? throw new NotFoundProblem('User', $owner);
        if (array_intersect($who->roleKeys, TicketService::STAFF_ROLES) === []) {
            throw new DomainProblem('owner-not-staff', 'The owner must be a staff member');
        }
    }

    /** May a staff caller see or plan for this student? The office by branch, teachers for students they teach. */
    private function coversStudent(string $student, ?string $branch): bool
    {
        if ($this->access->officeSees($branch)) {
            return true;
        }
        $staff = $this->access->callerStaffId();

        return $staff !== null && in_array($student, $this->access->teacherStudents($staff), true);
    }

    private function canSee(stdClass $p): bool
    {
        $mine = $this->access->callerStudents();
        if ($mine !== null) {
            return in_array((string) $p->student_id, $mine, true) && (bool) $p->parent_visible;
        }
        if ($p->owner_id === $this->access->me()) {
            return true;
        }
        $student = (string) $p->student_id;

        return $this->coversStudent($student, $this->people->studentBranches([$student])[$student] ?? null);
    }

    /**
     * @param  list<stdClass>  $rows
     * @return list<array<string, mixed>>
     */
    private function named(array $rows): array
    {
        $owners = $this->access->names(array_map(static fn (stdClass $r): string => (string) $r->owner_id, $rows));
        $students = [];
        foreach ($this->people->studentSummaries(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->student_id, $rows)))) as $s) {
            $students[$s->id] = $s->fullName['ar'] ?? null;
        }

        return array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'studentId' => (string) $r->student_id, 'studentName' => $students[(string) $r->student_id] ?? null,
            'ownerId' => (string) $r->owner_id, 'ownerName' => $owners[(string) $r->owner_id] ?? null, 'status' => (string) $r->status,
            'startsOn' => substr((string) $r->starts_on, 0, 10), 'reviewsOn' => substr((string) $r->reviews_on, 0, 10), 'parentVisible' => (bool) $r->parent_visible,
            'goals' => self::decode((string) $r->goals), 'version' => (int) $r->version, 'updatedAt' => Instant::toJson(Instant::fromDb((string) $r->updated_at)),
        ], $rows);
    }

    /** @param list<Goal> $goals */
    private static function encode(array $goals): string
    {
        return json_encode($goals, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<array<string, mixed>> */
    private static function decode(string $json): array
    {
        $v = json_decode($json, true);

        return is_array($v) ? array_values(array_filter($v, is_array(...))) : [];
    }
}
