<?php

declare(strict_types=1);

namespace App\Modules\Addons\Hr;

use App\Modules\Academic\AcademicApi;
use App\Modules\Academic\Api\CalendarEventInfo;
use App\Modules\Finance\Api\StaffLeave;
use App\Modules\Finance\Api\StaffLeaveDays;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\Api\StaffInfo;
use App\Modules\People\Api\StudentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Cache\TenantLocks;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

/**
 * M34 HR (Kotlin `LeaveService`): staff ask for leave, someone else approves it, and payroll reads the approved days. Working
 * days leave out the weekend and the branch's holidays; the annual entitlement counts working days per calendar year.
 *
 * @phpstan-type Leave array{id: string, staffId: string, staffName: array<string, string|null>|null, kind: string, from: string, to: string, workingDays: int,
 *     reason: string|null, status: string, comment: string|null, mine: bool}
 */
final readonly class LeaveService implements StaffLeave
{
    public const array KINDS = ['ANNUAL', 'SICK', 'UNPAID', 'MATERNITY', 'OTHER'];

    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private PeopleApi $people,
        private AcademicApi $academic,
        private NotificationApi $notifications,
        private TenantContext $context,
        private AuditTrail $audit,
        private TenantLocks $locks,
    ) {}

    /**
     * Approvers see their branches; everyone else sees their own requests.
     *
     * @return list<Leave>
     */
    public function list(?string $status): array
    {
        $me = $this->access->staffId();
        $approver = Authz::has('addons:hr:approve');
        $rows = array_filter(
            $this->rows(static fn (Builder $q): Builder => $q->orderByRaw("status = 'PENDING' desc")->latest('from_on')->limit(1000)),
            fn (stdClass $r): bool => ($status === null || $r->status === $status) && ($r->staff_id === $me || $approver && $this->access->inBranch((string) $r->branch_id)),
        );

        return $this->dto(array_values($rows));
    }

    /** @return array{annualDays: int} */
    public function settings(): array
    {
        $v = TenantDB::table('addon_hr_setting')->value('annual_days');

        return ['annualDays' => $v === null ? 21 : (int) $v];
    }

    /** @return array{annualDays: int} */
    public function saveSettings(int $annualDays): array
    {
        if ($annualDays < 0 || $annualDays > 365) {
            throw new DomainProblem('invalid-days', 'The yearly leave is 0 to 365 days');
        }
        TenantDB::transaction(function () use ($annualDays): void {
            TenantDB::upsert('addon_hr_setting', ['annual_days' => $annualDays], ['tenant_id'], ['annual_days']);
            $this->audit->record('hr.settings.update', 'HrSettings', null, after: ['annualDays' => $annualDays]);
        });

        return $this->settings();
    }

    /** @return array{staffId: string, year: int, annualDays: int, used: int, pending: int, remaining: int} */
    public function balance(?string $staffId, ?int $year): array
    {
        $s = $this->subject($staffId);
        $y = $year ?? $this->clock->today()->year;
        $entitled = $this->settings()['annualDays'];
        $used = $this->annualDaysIn($s, $y, ['APPROVED']);

        return ['staffId' => $s->id, 'year' => $y, 'annualDays' => $entitled, 'used' => $used, 'pending' => $this->annualDaysIn($s, $y, ['PENDING']), 'remaining' => $entitled - $used];
    }

    /**
     * @param  array{staffId: string|null, kind: string, from: CarbonImmutable, to: CarbonImmutable, reason: string|null}  $b
     * @return Leave
     */
    public function request(array $b): array
    {
        $s = $this->subject($b['staffId']);
        if (! in_array($b['kind'], self::KINDS, true)) {
            throw new DomainProblem('invalid-kind', "Unknown leave kind {$b['kind']}");
        }
        if ($b['to']->lessThan($b['from']) || $b['from']->diffInDays($b['to']) > 365) {
            throw new DomainProblem('invalid-range', 'Check the leave dates');
        }
        if ($b['kind'] === 'OTHER' && trim((string) $b['reason']) === '') {
            throw new DomainProblem('reason-required', 'Say what the leave is for');
        }
        $id = (string) Str::uuid7();
        // One request at a time per person, so two sent together cannot overlap.
        $this->locks->lock("leave:{$s->id}", 30)->block(10, fn () => TenantDB::transaction(function () use ($s, $b, $id): void {
            $from = $b['from']->toDateString();
            $to = $b['to']->toDateString();
            if (TenantDB::table('addon_hr_leave_request')->where('staff_id', $s->id)->whereIn('status', ['PENDING', 'APPROVED'])->where('from_on', '<=', $to)->where('to_on', '>=', $from)->exists()) {
                throw new ConflictProblem('leave-overlaps', 'There is already a request for some of these days');
            }
            $days = $this->workingDays($s->branchId, $b['from'], $b['to']);
            if ($days === []) {
                throw new DomainProblem('no-working-days', 'These days are already off');
            }
            if ($b['kind'] === 'ANNUAL') {
                $this->requireBalance($s, $days, null);
            }
            TenantDB::insert('addon_hr_leave_request', [
                'id' => $id, 'staff_id' => $s->id, 'branch_id' => $s->branchId, 'kind' => $b['kind'], 'from_on' => $from, 'to_on' => $to, 'working_days' => count($days),
                'reason' => $b['reason'] === null ? null : mb_substr(trim($b['reason']), 0, 500), 'created_at' => Instant::toDb($this->clock->now()),
                'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('hr.leave.request', 'LeaveRequest', $id, after: ['kind' => $b['kind'], 'from' => $from, 'to' => $to]);
        }));

        return $this->one($id);
    }

    /** @return Leave */
    public function review(string $id, string $decision, ?string $comment): array
    {
        TenantDB::transaction(function () use ($id, $decision, $comment): void {
            $r = $this->locked($id);
            if (! $this->access->inBranch((string) $r->branch_id)) {
                throw new NotFoundProblem('LeaveRequest', $id);
            }
            if ($r->staff_id === $this->access->staffId()) {
                throw new DomainProblem('self-approval', 'Someone else must decide your leave');
            }
            if ($r->status !== 'PENDING') {
                throw new ConflictProblem('already-decided', "The request is {$r->status}");
            }
            $status = match ($decision) {
                'APPROVE' => 'APPROVED',
                'REJECT' => 'REJECTED',
                default => throw new DomainProblem('invalid-decision', 'Approve or reject the request'),
            };
            if ($status === 'REJECTED' && trim((string) $comment) === '') {
                throw new DomainProblem('comment-required', 'Say why the request is rejected');
            }
            $s = $this->people->staff([(string) $r->staff_id])[(string) $r->staff_id] ?? null;
            $from = self::day($r->from_on);
            $to = self::day($r->to_on);
            if ($status === 'APPROVED' && $r->kind === 'ANNUAL' && $s !== null) {
                $this->requireBalance($s, $this->workingDays((string) $r->branch_id, $from, $to), $id);
            }
            TenantDB::table('addon_hr_leave_request')->where('id', $id)->update([
                'status' => $status, 'decided_at' => Instant::toDb($this->clock->now()), 'decided_by' => $this->context->require()->requireUser(),
                'comment' => $comment === null ? null : mb_substr(trim($comment), 0, 500),
            ]);
            $this->audit->record('hr.leave.review', 'LeaveRequest', $id, before: ['status' => 'PENDING'], after: ['status' => $status]);
            if ($s?->userId !== null) {
                $this->notifications->notify(new NotificationRequest(
                    [$s->userId], 'hr.leave-decided', NotificationCategory::System,
                    ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'status' => $status === 'APPROVED' ? 'تمت الموافقة' : 'مرفوض'], "leave:{$id}:{$status}",
                ));
            }
        });

        return $this->one($id);
    }

    /**
     * The requester withdraws a request that is waiting, or an approved leave that has not started.
     *
     * @return Leave
     */
    public function cancel(string $id): array
    {
        TenantDB::transaction(function () use ($id): void {
            $r = $this->locked($id);
            if ($r->staff_id !== $this->access->staffId() && ! (Authz::has('addons:hr:approve') && $this->access->inBranch((string) $r->branch_id))) {
                throw new NotFoundProblem('LeaveRequest', $id);
            }
            if ($r->status !== 'PENDING' && ! ($r->status === 'APPROVED' && self::day($r->from_on)->greaterThan($this->clock->today()))) {
                throw new ConflictProblem('leave-started', 'This leave can no longer be cancelled');
            }
            TenantDB::table('addon_hr_leave_request')->where('id', $id)->update([
                'status' => 'CANCELLED', 'decided_at' => Instant::toDb($this->clock->now()), 'decided_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('hr.leave.cancel', 'LeaveRequest', $id, before: ['status' => (string) $r->status]);
        });

        return $this->one($id);
    }

    /** For payroll, which divides a month's base by 30: every calendar day of the leave counts, weekends included. */
    public function approved(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->rows(static fn (Builder $q): Builder => $q->where('status', 'APPROVED')->where('from_on', '<=', $to->toDateString())->where('to_on', '>=', $from->toDateString()));

        return array_map(static function (stdClass $r) use ($from, $to): StaffLeaveDays {
            $days = [];
            for ($d = CarbonImmutable::parse(max(self::day($r->from_on)->toDateString(), $from->toDateString()), 'UTC'), $end = min(self::day($r->to_on)->toDateString(), $to->toDateString());
                $d->toDateString() <= $end; $d = $d->addDay()) {
                $days[] = $d->toDateString();
            }

            return new StaffLeaveDays((string) $r->staff_id, $r->kind !== 'UNPAID', $days);
        }, $rows);
    }

    /** The staff member a request or balance is about: oneself, or (for approvers) someone in their branches. */
    private function subject(?string $staffId): StaffInfo
    {
        $me = $this->access->staffId();
        $id = $staffId ?? $me ?? throw new DomainProblem('staff-required', 'Your account has no staff record. Choose the staff member');
        $s = $this->people->staff([$id])[$id] ?? null;
        if ($s === null || $id !== $me && ! (Authz::has('addons:hr:approve') && $this->access->inBranch($s->branchId))) {
            throw new NotFoundProblem('Staff', $id);
        }

        return $s;
    }

    /** @return list<CarbonImmutable> */
    private function workingDays(string $branchId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $weekend = $this->clock->weekend();
        $holidays = array_filter($this->academic->events($branchId, $from, $to), static fn (CalendarEventInfo $e): bool => $e->kind === 'HOLIDAY');
        $out = [];
        for ($d = $from; $d->lessThanOrEqualTo($to); $d = $d->addDay()) {
            if (in_array($d->dayOfWeekIso, $weekend, true)) {
                continue;
            }
            if (array_any($holidays, static fn (CalendarEventInfo $h): bool => $d->toDateString() >= $h->startsOn->toDateString() && $d->toDateString() <= $h->endsOn->toDateString())) {
                continue;
            }
            $out[] = $d;
        }

        return $out;
    }

    /** @param  list<string>  $statuses */
    private function annualDaysIn(StaffInfo $staff, int $year, array $statuses, ?string $except = null): int
    {
        $rows = $this->rows(static fn (Builder $q): Builder => $q->where('staff_id', $staff->id)->where('kind', 'ANNUAL')
            ->where('from_on', '<=', sprintf('%04d-12-31', $year))->where('to_on', '>=', sprintf('%04d-01-01', $year)));
        $n = 0;
        foreach ($rows as $r) {
            if (in_array($r->status, $statuses, true) && $r->id !== $except) {
                $n += count(array_filter($this->workingDays($staff->branchId, self::day($r->from_on), self::day($r->to_on)), static fn (CarbonImmutable $d): bool => $d->year === $year));
            }
        }

        return $n;
    }

    /** @param  list<CarbonImmutable>  $days */
    private function requireBalance(StaffInfo $s, array $days, ?string $except): void
    {
        $entitled = $this->settings()['annualDays'];
        $byYear = [];
        foreach ($days as $d) {
            $byYear[$d->year] = ($byYear[$d->year] ?? 0) + 1;
        }
        foreach ($byYear as $year => $count) {
            $left = $entitled - $this->annualDaysIn($s, $year, ['APPROVED', 'PENDING'], $except);
            if ($count > $left) {
                throw new DomainProblem('leave-balance', "Only {$left} days of annual leave are left in {$year}", ['remaining' => max(0, $left), 'year' => $year]);
            }
        }
    }

    private function locked(string $id): stdClass
    {
        return TenantDB::table('addon_hr_leave_request')->where('id', $id)->lockForUpdate()->first() ?? throw new NotFoundProblem('LeaveRequest', $id);
    }

    /** @return Leave */
    private function one(string $id): array
    {
        return $this->dto($this->rows(static fn (Builder $q): Builder => $q->where('id', $id)))[0];
    }

    /**
     * @param  callable(Builder): Builder  $where
     * @return list<stdClass>
     */
    private function rows(callable $where): array
    {
        return array_values($where(TenantDB::table('addon_hr_leave_request'))->get()->all());
    }

    /**
     * @param  list<stdClass>  $list
     * @return list<Leave>
     */
    private function dto(array $list): array
    {
        $staff = $this->people->staff(array_values(array_unique(array_map(static fn (stdClass $r): string => (string) $r->staff_id, $list))));
        $me = $this->access->staffId();

        return array_map(static fn (stdClass $r): array => [
            'id' => (string) $r->id, 'staffId' => (string) $r->staff_id, 'staffName' => ($staff[(string) $r->staff_id] ?? null)?->fullName, 'kind' => (string) $r->kind,
            'from' => self::day($r->from_on)->toDateString(), 'to' => self::day($r->to_on)->toDateString(), 'workingDays' => (int) $r->working_days,
            'reason' => $r->reason === null ? null : (string) $r->reason, 'status' => (string) $r->status, 'comment' => $r->comment === null ? null : (string) $r->comment,
            'mine' => $r->staff_id === $me,
        ], $list);
    }

    private static function day(mixed $v): CarbonImmutable
    {
        return CarbonImmutable::parse(substr((string) $v, 0, 10), 'UTC');
    }
}
