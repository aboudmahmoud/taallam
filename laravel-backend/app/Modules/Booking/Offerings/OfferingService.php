<?php

declare(strict_types=1);

namespace App\Modules\Booking\Offerings;

use App\Modules\Booking\Support\Caller;
use App\Modules\Booking\Support\OfferingRow;
use App\Modules\Booking\Support\SessionRow;
use App\Modules\Booking\Support\TutoringAccess;
use App\Modules\Booking\Support\TutoringCalendar;
use App\Modules\Booking\Support\TutoringStore;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\BranchInfo;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

/**
 * Tutoring offerings and their sessions (Kotlin `OfferingService`, R26.1).
 *
 * @phpstan-type OfferingInput array{branchId: string, subjectId: string, gradeNodeId: string|null, teacherId: string, title: array{ar: string, en: string|null},
 *     description: array{ar: string, en: string|null}|null, pricing: string, price: array{amountMinor: int, currency: string}, capacity: int, teacherSharePct: float|null,
 *     openToExternal: bool|null, cancellationPolicy: array{fullRefundHoursBefore: int|null, partialRefundHoursBefore: int|null, partialRefundPct: float|null}|null, status: string|null}
 * @phpstan-type SessionInput array{startsAt: CarbonImmutable, endsAt: CarbonImmutable, roomId: string|null, onlineUrl: string|null}
 */
final readonly class OfferingService
{
    public const int MAX_SESSION_HOURS = 6;

    public const int CATALOG_DAYS = 30;

    public function __construct(
        private TutoringStore $store,
        private TutoringAccess $access,
        private PeopleApi $people,
        private TutoringCalendar $calendar,
        private TenancyApi $tenancy,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /** @param OfferingInput $b */
    private function validate(array $b): void
    {
        if (! in_array($b['pricing'], ['PER_SESSION', 'MONTHLY'], true)) {
            throw new DomainProblem('invalid-pricing', 'pricing is PER_SESSION or MONTHLY');
        }
        if ($b['capacity'] < 1 || $b['capacity'] > 500) {
            throw new DomainProblem('invalid-capacity', 'Capacity must be between 1 and 500');
        }
        if ($b['price']['amountMinor'] < 0) {
            throw new DomainProblem('invalid-amount', 'The price cannot be negative');
        }
        if (preg_match('/^[A-Z]{3}$/', $b['price']['currency']) !== 1) {
            throw new DomainProblem('invalid-currency', 'Use an ISO 4217 currency code');
        }
        $pct = $b['teacherSharePct'] ?? 50.0;
        if ($pct < 0 || $pct > 100) {
            throw new DomainProblem('invalid-share', "The teacher's share is between 0 and 100 percent");
        }
        [$full, $partial, $partialPct] = self::policy($b['cancellationPolicy']);
        if ($full < $partial || $partial < 0) {
            throw new DomainProblem('invalid-policy', 'Full-refund hours must be at least the partial-refund hours');
        }
        if ($partialPct < 0 || $partialPct > 100) {
            throw new DomainProblem('invalid-policy', 'The partial refund is between 0 and 100 percent');
        }
        if (mb_strlen($b['title']['ar']) > 200) {
            throw new DomainProblem('invalid-title', 'The title is too long');
        }
        if (! isset($this->people->staff([$b['teacherId']])[$b['teacherId']])) {
            throw new NotFoundProblem('Staff', $b['teacherId']);
        }
    }

    /**
     * @param  array{fullRefundHoursBefore: int|null, partialRefundHoursBefore: int|null, partialRefundPct: float|null}|null  $p
     * @return array{0: int, 1: int, 2: float}
     */
    private static function policy(?array $p): array
    {
        return [$p['fullRefundHoursBefore'] ?? 24, $p['partialRefundHoursBefore'] ?? 6, $p['partialRefundPct'] ?? 50.0];
    }

    private static function decimal(float $v): string
    {
        return number_format($v, 2, '.', '');
    }

    /**
     * @param  OfferingInput  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        return TenantDB::transaction(function () use ($b): array {
            $this->access->requireStaffOf($b['branchId']);
            if (array_filter($this->tenancy->branches(), static fn (BranchInfo $x): bool => $x->id === $b['branchId']) === []) {
                throw new NotFoundProblem('Branch', $b['branchId']);
            }
            $this->validate($b);
            $id = (string) Str::uuid7();
            $now = Instant::toDb($this->calendar->now());
            $user = $this->context->require()->userId;
            [$full, $partial, $partialPct] = self::policy($b['cancellationPolicy']);
            TenantDB::insert('booking_offering', [
                'id' => $id, 'branch_id' => $b['branchId'], 'subject_id' => $b['subjectId'], 'grade_node_id' => $b['gradeNodeId'], 'teacher_id' => $b['teacherId'],
                'title' => TutoringStore::textJson($b['title']), 'description' => TutoringStore::textJson($b['description']), 'pricing' => $b['pricing'],
                'price_minor' => $b['price']['amountMinor'], 'currency' => $b['price']['currency'], 'capacity' => $b['capacity'],
                'teacher_share_pct' => self::decimal($b['teacherSharePct'] ?? 50.0), 'open_to_external' => $b['openToExternal'] ?? false,
                'full_refund_hours' => $full, 'partial_refund_hours' => $partial, 'partial_refund_pct' => self::decimal($partialPct),
                'created_at' => $now, 'created_by' => $user, 'updated_at' => $now, 'updated_by' => $user,
            ]);
            $this->audit->record('tutoring.offering.create', 'TutoringOffering', $id, after: ['title' => $b['title']['ar'], 'capacity' => $b['capacity'], 'price' => $b['price']['amountMinor']]);

            return $this->get($id);
        });
    }

    /**
     * @param  OfferingInput  $b
     * @param  Closure(string): mixed  $onCapacityGrown  called with each upcoming session's id when the capacity grows
     * @return array<string, mixed>
     */
    public function update(string $id, array $b, Closure $onCapacityGrown): array
    {
        return TenantDB::transaction(function () use ($id, $b, $onCapacityGrown): array {
            $o = $this->store->offering($id) ?? throw new NotFoundProblem('TutoringOffering', $id);
            $this->access->requireStaffOf($o->branchId);
            if ($b['branchId'] !== $o->branchId) {
                throw new DomainProblem('branch-fixed', 'An offering cannot move to another branch');
            }
            $this->validate($b);
            $now = $this->calendar->now();
            $upcoming = $this->store->sessions(static fn (Builder $q): Builder => $q->where('offering_id', $id)->where('status', 'SCHEDULED')->where('ends_at', '>', Instant::toDb($now)));
            $most = 0;
            foreach ($upcoming as $s) {
                $most = max($most, $this->store->taken($s->id, $now));
            }
            if ($b['capacity'] < $most) {
                throw new DomainProblem('capacity-below-bookings', "{$most} seats are already taken in an upcoming session", ['taken' => $most]);
            }
            [$full, $partial, $partialPct] = self::policy($b['cancellationPolicy']);
            $status = $b['status'] ?? $o->status;
            if (! in_array($status, ['ACTIVE', 'ARCHIVED'], true)) {
                throw new DomainProblem('invalid-status', 'status is ACTIVE or ARCHIVED');
            }
            TenantDB::table('booking_offering')->where('id', $id)->update([
                'subject_id' => $b['subjectId'], 'grade_node_id' => $b['gradeNodeId'], 'teacher_id' => $b['teacherId'], 'title' => TutoringStore::textJson($b['title']),
                'description' => TutoringStore::textJson($b['description']), 'pricing' => $b['pricing'], 'price_minor' => $b['price']['amountMinor'],
                'currency' => $b['price']['currency'], 'capacity' => $b['capacity'], 'teacher_share_pct' => $b['teacherSharePct'] === null ? $o->sharePct : self::decimal($b['teacherSharePct']),
                'open_to_external' => $b['openToExternal'] ?? $o->openToExternal, 'full_refund_hours' => $full, 'partial_refund_hours' => $partial,
                'partial_refund_pct' => self::decimal($partialPct), 'status' => $status, 'version' => $o->version + 1, 'updated_at' => Instant::toDb($now),
                'updated_by' => $this->context->require()->userId,
            ]);
            $this->audit->record('tutoring.offering.update', 'TutoringOffering', $id, before: ['capacity' => $o->capacity, 'price' => $o->priceMinor],
                after: ['capacity' => $b['capacity'], 'price' => $b['price']['amountMinor']]);
            if ($b['capacity'] > $o->capacity) {
                foreach ($upcoming as $s) {
                    $onCapacityGrown($s->id);
                }
            }

            return $this->get($id);
        });
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $o = $this->store->offering($id) ?? throw new NotFoundProblem('TutoringOffering', $id);
        if (! $this->visible($o)) {
            throw new NotFoundProblem('TutoringOffering', $id);
        }
        $now = $this->calendar->now();

        return $this->dtos([$o], $now, $now->addDays(self::CATALOG_DAYS), $this->access->seesOffering($o->branchId, $o->teacherId))[0];
    }

    private function visible(OfferingRow $o): bool
    {
        $c = $this->access->caller();

        return match ($c->kind) {
            Caller::STAFF => $c->coversBranch($o->branchId),
            Caller::TEACHER => $o->teacherId === $c->staffId || $o->status === 'ACTIVE',
            default => $o->status === 'ACTIVE' && ($o->openToExternal || array_all($c->learners, fn (string $l): bool => $this->access->external($l) === null)),
        };
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        $now = $this->calendar->now();
        $c = $this->access->caller();
        $all = array_values(array_filter($this->store->offerings(), fn (OfferingRow $o): bool => $c->isStaff() ? $c->coversBranch($o->branchId) : $this->visible($o)));
        $groups = [];
        foreach ($all as $o) {
            $groups[$this->access->seesOffering($o->branchId, $o->teacherId) ? 1 : 0][] = $o;
        }
        $out = [];
        // As Kotlin's groupBy: groups in the order their first offering appears.
        foreach ($groups as $staff => $list) {
            array_push($out, ...$this->dtos($list, $now, $now->addDays(self::CATALOG_DAYS), $staff === 1));
        }

        return $out;
    }

    /**
     * Public catalog (R26.1): open offerings with their upcoming sessions and seats left. No meeting links, no learners.
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(string $tenantCode, ?string $subjectId, ?string $gradeNodeId, ?string $teacherId, ?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        $tenantId = $this->tenancy->findTenantIdByCode($tenantCode) ?? throw new NotFoundProblem('Tenant', $tenantCode);
        $current = $this->context->current();
        $public = new RequestContext($tenantId, locale: $current->locale ?? 'ar', requestId: $current?->requestId);

        return $this->context->runWith($public, function () use ($tenantCode, $subjectId, $gradeNodeId, $teacherId, $from, $to): array {
            if (! $this->tenancy->isEnabled('tutoring')) {
                throw new NotFoundProblem('Tenant', $tenantCode);
            }
            $now = $this->calendar->now();
            $zone = $this->calendar->zone();
            $start = $from === null ? $now : CarbonImmutable::parse($from->toDateString(), $zone)->utc()->max($now);
            $end = $to === null ? $now->addDays(self::CATALOG_DAYS) : CarbonImmutable::parse($to->addDay()->toDateString(), $zone)->utc();
            if (! $end->isAfter($start)) {
                throw new DomainProblem('invalid-range', 'to must be after from');
            }
            if ($start->diffInSeconds($end) > 120 * 86400) {
                throw new DomainProblem('invalid-range', 'Ask for at most 120 days');
            }
            $offerings = array_values(array_filter(
                $this->store->offerings(static fn (Builder $q): Builder => $q->where('status', 'ACTIVE')->where('open_to_external', true)),
                static fn (OfferingRow $o): bool => ($subjectId === null || $o->subjectId === $subjectId) && ($gradeNodeId === null || $o->gradeNodeId === $gradeNodeId)
                    && ($teacherId === null || $o->teacherId === $teacherId),
            ));

            return array_values(array_filter($this->dtos($offerings, $start, $end, false), static fn (array $d): bool => $d['upcomingSessions'] !== []));
        });
    }

    /**
     * @param  list<OfferingRow>  $list
     * @return list<array<string, mixed>>
     */
    public function dtos(array $list, CarbonImmutable $from, CarbonImmutable $to, bool $staffView): array
    {
        if ($list === []) {
            return [];
        }
        $ids = array_map(static fn (OfferingRow $o): string => $o->id, $list);
        $sessions = [];
        foreach ($this->store->sessions(static fn (Builder $q): Builder => $q->whereIn('offering_id', $ids)->where('status', 'SCHEDULED')
            ->where('starts_at', '>=', Instant::toDb($from))->where('starts_at', '<', Instant::toDb($to))) as $s) {
            $sessions[$s->offeringId][] = $s;
        }
        $counts = $this->store->seatCounts(array_merge(...array_map(static fn (array $l): array => array_map(static fn (SessionRow $s): string => $s->id, $l), array_values($sessions))), $this->calendar->now());
        $teachers = $this->people->staff(array_values(array_unique(array_map(static fn (OfferingRow $o): string => $o->teacherId, $list))));

        return array_map(static function (OfferingRow $o) use ($sessions, $counts, $teachers, $staffView): array {
            $upcoming = [];
            foreach (array_slice($sessions[$o->id] ?? [], 0, 40) as $s) {
                [$taken, $waiting] = $counts[$s->id] ?? [0, 0];
                $upcoming[] = self::sessionDto($s, $staffView ? $s->onlineUrl : null, max(0, $o->capacity - $taken), $waiting);
            }

            return [
                'id' => $o->id, 'branchId' => $o->branchId, 'subjectId' => $o->subjectId, 'gradeNodeId' => $o->gradeNodeId, 'teacherId' => $o->teacherId,
                'teacherName' => $teachers[$o->teacherId]->fullName['ar'] ?? null, 'title' => $o->title, 'description' => $o->description, 'pricing' => $o->pricing,
                'price' => ['amountMinor' => $o->priceMinor, 'currency' => $o->currency], 'capacity' => $o->capacity,
                'teacherSharePct' => $staffView ? (float) $o->sharePct : null, 'openToExternal' => $o->openToExternal,
                'cancellationPolicy' => ['fullRefundHoursBefore' => $o->fullRefundHours, 'partialRefundHoursBefore' => $o->partialRefundHours, 'partialRefundPct' => (float) $o->partialRefundPct],
                'upcomingSessions' => $upcoming, 'status' => $o->status,
            ];
        }, $list);
    }

    /** @return array<string, mixed> */
    public static function sessionDto(SessionRow $s, ?string $onlineUrl, int $seatsLeft, int $waiting): array
    {
        return [
            'id' => $s->id, 'offeringId' => $s->offeringId, 'startsAt' => Instant::toJson($s->startsAt), 'endsAt' => Instant::toJson($s->endsAt), 'roomId' => $s->roomId,
            'onlineUrl' => $onlineUrl, 'seatsLeft' => $seatsLeft, 'waitlistCount' => $waiting, 'status' => $s->status,
        ];
    }

    /**
     * Schedules sessions (R26.1); a teacher or room double-booked against another tutoring session is a 409 schedule-conflict.
     *
     * @param  list<SessionInput>  $list
     * @return list<array<string, mixed>>
     */
    public function schedule(string $offeringId, array $list): array
    {
        return TenantDB::transaction(function () use ($offeringId, $list): array {
            $o = $this->store->offering($offeringId) ?? throw new NotFoundProblem('TutoringOffering', $offeringId);
            $this->access->requireStaffOf($o->branchId);
            if ($o->status !== 'ACTIVE') {
                throw new DomainProblem('offering-archived', 'The offering is archived');
            }
            if ($list === [] || count($list) > 100) {
                throw new DomainProblem('invalid-sessions', 'Send between 1 and 100 sessions');
            }
            $now = $this->calendar->now();
            foreach ($list as $s) {
                if (! $s['endsAt']->isAfter($s['startsAt'])) {
                    throw new DomainProblem('invalid-session', 'A session must end after it starts');
                }
                if ($s['startsAt']->diffInSeconds($s['endsAt']) > self::MAX_SESSION_HOURS * 3600) {
                    throw new DomainProblem('invalid-session', 'A session lasts at most 6 hours');
                }
                if (! $s['startsAt']->isAfter($now)) {
                    throw new DomainProblem('session-in-past', 'Sessions are scheduled in the future');
                }
                if ($s['onlineUrl'] !== null && ! str_starts_with($s['onlineUrl'], 'https://')) {
                    throw new DomainProblem('invalid-online-url', 'The online link must be https');
                }
            }
            $min = Instant::toDb(min(array_map(static fn (array $s): CarbonImmutable => $s['startsAt'], $list)));
            $max = Instant::toDb(max(array_map(static fn (array $s): CarbonImmutable => $s['endsAt'], $list)));
            $teacherSessions = $this->store->sessions(static fn (Builder $q): Builder => $q->where('status', 'SCHEDULED')->where('ends_at', '>', $min)->where('starts_at', '<', $max)
                ->whereIn('offering_id', TenantDB::table('booking_offering')->select('id')->where('teacher_id', $o->teacherId)->whereNull('deleted_at')));
            $roomIds = array_values(array_unique(array_filter(array_map(static fn (array $s): ?string => $s['roomId'], $list), is_string(...))));
            $roomSessions = $roomIds === [] ? [] : $this->store->sessions(static fn (Builder $q): Builder => $q->where('status', 'SCHEDULED')->whereIn('room_id', $roomIds)
                ->where('ends_at', '>', $min)->where('starts_at', '<', $max));
            $overlaps = static fn (CarbonImmutable $a, CarbonImmutable $b, CarbonImmutable $c, CarbonImmutable $d): bool => $a->isBefore($d) && $c->isBefore($b);
            $conflicts = [];
            foreach ($list as $i => $s) {
                $date = $this->calendar->dateOf($s['startsAt'])->toDateString();
                foreach ($teacherSessions as $t) {
                    if ($overlaps($s['startsAt'], $s['endsAt'], $t->startsAt, $t->endsAt)) {
                        $conflicts[] = self::conflict('TEACHER', $date, $o->teacherId, $t->id, 'The teacher has another tutoring session at this time');
                        break;
                    }
                }
                if ($s['roomId'] !== null) {
                    foreach ($roomSessions as $r) {
                        if ($r->roomId === $s['roomId'] && $overlaps($s['startsAt'], $s['endsAt'], $r->startsAt, $r->endsAt)) {
                            $conflicts[] = self::conflict('ROOM', $date, $s['roomId'], $r->id, 'The room is taken at this time');
                            break;
                        }
                    }
                }
                foreach (array_slice($list, 0, $i) as $earlier) {
                    if ($overlaps($s['startsAt'], $s['endsAt'], $earlier['startsAt'], $earlier['endsAt'])) {
                        $conflicts[] = self::conflict('TEACHER', $date, $o->teacherId, null, 'Two of the new sessions overlap');
                        break;
                    }
                }
            }
            if ($conflicts !== []) {
                throw new ConflictProblem('schedule-conflict', (string) $conflicts[0]['message'], ['conflicts' => $conflicts]);
            }
            $user = $this->context->require()->userId;
            $at = Instant::toDb($now);
            $created = [];
            foreach ($list as $s) {
                $id = (string) Str::uuid7();
                TenantDB::insert('booking_session', [
                    'id' => $id, 'offering_id' => $offeringId, 'starts_at' => Instant::toDb($s['startsAt']), 'ends_at' => Instant::toDb($s['endsAt']), 'room_id' => $s['roomId'],
                    'online_url' => $s['onlineUrl'], 'created_at' => $at, 'created_by' => $user, 'updated_at' => $at, 'updated_by' => $user,
                ]);
                $created[] = self::sessionDto(new SessionRow($id, $offeringId, $s['startsAt'], $s['endsAt'], $s['roomId'], $s['onlineUrl'], 'SCHEDULED'), $s['onlineUrl'], $o->capacity, 0);
            }
            $this->audit->record('tutoring.sessions.schedule', 'TutoringOffering', $offeringId, after: ['sessions' => count($created)]);

            return $created;
        });
    }

    /** @return array<string, mixed> */
    private static function conflict(string $kind, string $date, ?string $resource, ?string $existing, string $message): array
    {
        return ['kind' => $kind, 'severity' => 'ERROR', 'periodSlotId' => null, 'date' => $date, 'resourceId' => $resource, 'existingEntryId' => $existing, 'message' => $message];
    }
}
