<?php

declare(strict_types=1);

namespace App\Modules\Addons\Events;

use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\FinanceApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

/**
 * M34 events and trips (Kotlin `EventService`): the guardian agrees (or not) for each child; agreeing to an event with a fee
 * issues the invoice.
 *
 * @phpstan-type Consent array{studentId: string, studentName: array<string, string|null>|null, consent: bool, note: string|null, invoiceId: string|null, paid: bool|null, answeredAt: string|null}
 * @phpstan-type Row array{id: string, branchId: string, kind: string, title: array<string, string|null>, description: array<string, string|null>|null, startsAt: CarbonImmutable,
 *     endsAt: CarbonImmutable|null, location: string|null, fee: int, currency: string, requiresConsent: bool, deadline: CarbonImmutable|null, classes: list<string>, capacity: int|null, cancelled: bool}
 */
final readonly class EventService
{
    public const array KINDS = ['EVENT', 'TRIP', 'MEETING', 'COMPETITION'];

    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private PeopleApi $people,
        private FinanceApi $finance,
        private NotificationApi $notifications,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * Events from a month ago on; families see those for their children, staff those of their branches.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $all = $this->rows(TenantDB::table('addon_events_event')->where('starts_at', '>', Instant::toDb($this->clock->now()->subDays(30)))->oldest('starts_at')->limit(500));
        $family = $this->access->family();
        if ($family === null) {
            return array_values(array_map(fn (array $r): array => $this->dto($r, []), array_filter($all, fn (array $r): bool => $this->access->inBranch($r['branchId']))));
        }
        $branches = $this->people->studentBranches($family);
        $classes = $this->people->currentClasses($family);
        $out = [];
        foreach ($all as $r) {
            $children = self::children($r, $family, $branches, $classes);
            if ($children !== []) {
                $out[] = $this->dto($r, $children);
            }
        }

        return $out;
    }

    /**
     * @param  array{branchId: string|null, kind: string, title: array{ar: string, en: string|null}, description: array{ar: string, en: string|null}|null, startsAt: CarbonImmutable,
     *     endsAt: CarbonImmutable|null, location: string|null, fee: array{amountMinor: int, currency: string}|null, requiresConsent: bool|null, consentDeadline: CarbonImmutable|null,
     *     audienceClassIds: list<string>, capacity: int|null}  $b
     * @return array<string, mixed>
     */
    public function create(array $b): array
    {
        $branch = $this->access->branch($b['branchId']);
        $now = $this->clock->now();
        $currency = $this->clock->currency();
        if (! in_array($b['kind'], self::KINDS, true)) {
            throw new DomainProblem('invalid-kind', "Unknown event kind {$b['kind']}");
        }
        if (! $b['startsAt']->greaterThan($now)) {
            throw new DomainProblem('starts-in-past', 'The event must start in the future');
        }
        if ($b['endsAt'] !== null && ! $b['endsAt']->greaterThan($b['startsAt'])) {
            throw new DomainProblem('invalid-range', 'The event ends before it starts');
        }
        if ($b['consentDeadline'] !== null && $b['consentDeadline']->greaterThan($b['startsAt'])) {
            throw new DomainProblem('invalid-deadline', 'The deadline is after the start');
        }
        if ($b['capacity'] !== null && $b['capacity'] < 1) {
            throw new DomainProblem('invalid-capacity', 'The capacity is at least 1');
        }
        if ($b['fee'] !== null && ($b['fee']['amountMinor'] < 0 || $b['fee']['currency'] !== $currency)) {
            throw new DomainProblem('invalid-amount', "The fee is zero or more in {$currency}");
        }
        $this->access->requireClasses($branch, $b['audienceClassIds']);
        $fee = $b['fee']['amountMinor'] ?? 0;
        $id = (string) Str::uuid7();
        TenantDB::transaction(function () use ($b, $id, $branch, $fee, $currency, $now): void {
            TenantDB::insert('addon_events_event', [
                'id' => $id, 'branch_id' => $branch, 'kind' => $b['kind'], 'title' => json_encode($b['title'], JSON_UNESCAPED_UNICODE),
                'description' => $b['description'] === null ? null : json_encode($b['description'], JSON_UNESCAPED_UNICODE), 'starts_at' => Instant::toDb($b['startsAt']),
                'ends_at' => $b['endsAt'] === null ? null : Instant::toDb($b['endsAt']), 'location' => $b['location'] === null ? null : mb_substr(trim($b['location']), 0, 255),
                'fee_minor' => $fee, 'currency' => $currency,
                // Nobody is charged, or taken off the premises, without a guardian's yes.
                'requires_consent' => ($b['requiresConsent'] ?? false) || $fee > 0 || $b['kind'] === 'TRIP',
                'consent_deadline' => $b['consentDeadline'] === null ? null : Instant::toDb($b['consentDeadline']), 'audience_class_ids' => json_encode($b['audienceClassIds']),
                'capacity' => $b['capacity'], 'created_at' => Instant::toDb($now), 'created_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('events.event.create', 'SchoolEvent', $id, after: ['kind' => $b['kind'], 'fee' => $fee]);
            $users = array_values(array_unique(array_merge([], ...array_values($this->people->guardianUsers($this->access->studentsOf($branch, $b['audienceClassIds']))))));
            if ($users !== []) {
                $this->notifications->notify(new NotificationRequest(
                    $users, 'events.created', NotificationCategory::Announcement, ['event.title' => $b['title']['ar'], 'startsAt' => $this->clock->shown($b['startsAt'])],
                    "event:{$id}", "taallam://events/{$id}",
                ));
            }
        });

        return $this->dto($this->row($id, false), []);
    }

    /**
     * Staff: who answered what.
     *
     * @return list<Consent>
     */
    public function consentsOf(string $id): array
    {
        $r = $this->row($id, false);
        if (! $this->access->inBranch($r['branchId'])) {
            throw new NotFoundProblem('SchoolEvent', $id);
        }
        $list = $this->consents($id, null);
        $names = $this->access->names(array_column($list, 'studentId'));

        return array_map(static fn (array $c): array => ['studentName' => $names[$c['studentId']] ?? null, ...$c], $list);
    }

    /**
     * A guardian answers for a child, and may change the answer until the deadline while nothing was paid.
     *
     * @return Consent
     */
    public function answer(string $id, string $studentId, bool $consent, ?string $note): array
    {
        TenantDB::transaction(function () use ($id, $studentId, $consent, $note): void {
            // The event row is locked, so the last seat goes to one child only.
            $r = $this->row($id, true);
            $family = $this->access->family() ?? [];
            if (! in_array($studentId, $family, true)
                || self::children($r, [$studentId], $this->people->studentBranches([$studentId]), $this->people->currentClasses([$studentId])) === []) {
                throw new NotFoundProblem('SchoolEvent', $id);
            }
            if ($r['cancelled']) {
                throw new ConflictProblem('event-cancelled', 'The event was cancelled');
            }
            if (! $r['requiresConsent']) {
                throw new DomainProblem('consent-not-needed', 'This event needs no reply');
            }
            $now = $this->clock->now();
            if (! $now->lessThan($r['deadline'] ?? $r['startsAt'])) {
                throw new DomainProblem('deadline-passed', 'The time to reply has passed');
            }
            $old = TenantDB::table('addon_events_consent')->where('event_id', $id)->where('student_id', $studentId)->first(['consent', 'invoice_id', 'round']);
            $invoice = $old?->invoice_id === null ? null : (string) $old->invoice_id;
            $round = $old === null ? 1 : (int) $old->round;
            if ($consent && ! (bool) $old?->consent) {
                if ($r['capacity'] !== null && $this->seatsTaken($id) >= $r['capacity']) {
                    throw new DomainProblem('event-full', 'No seats are left');
                }
                if ($r['fee'] > 0) {
                    if ($old !== null) {
                        $round++;
                    }
                    // Due by the deadline at the latest, never in the past.
                    $last = CarbonImmutable::parse(($r['deadline'] ?? $r['startsAt'])->setTimezone($this->clock->zone())->toDateString(), 'UTC');
                    $due = $last->greaterThan($this->clock->today()) ? $last : $this->clock->today();
                    $invoice = $this->finance->charge(new ChargeRequest($studentId, 'EVENT', ['ar' => (string) ($r['title']['ar'] ?? ''), 'en' => $r['title']['en'] ?? null], $r['fee'], $r['currency'], $due,
                        // The source key holds 64 characters, fewer than the event, the student and the round need.
                        'event:'.substr(hash('sha256', "{$id}:{$studentId}:{$round}"), 0, 48)));
                }
            } elseif (! $consent && $invoice !== null) {
                if (! $this->finance->cancelCharge($invoice, 'Consent withdrawn')) {
                    throw new ConflictProblem('event-paid', 'The fee was paid. Ask the school for a refund');
                }
                $invoice = null;
            }
            TenantDB::upsert('addon_events_consent', [
                'id' => (string) Str::uuid7(), 'event_id' => $id, 'student_id' => $studentId, 'consent' => $consent, 'note' => $note === null ? null : mb_substr(trim($note), 0, 500),
                'invoice_id' => $invoice, 'round' => $round, 'answered_at' => Instant::toDb($now), 'answered_by' => $this->context->require()->requireUser(),
            ], ['event_id', 'student_id'], ['consent', 'note', 'invoice_id', 'round', 'answered_at', 'answered_by']);
            $this->audit->record('events.consent.answer', 'SchoolEvent', $id, after: ['studentId' => $studentId, 'consent' => $consent]);
        });

        return $this->consents($id, [$studentId])[0];
    }

    /**
     * Cancels an event: unpaid fees are cancelled, and a refund is requested for each paid one (a second person approves it).
     *
     * @return array<string, mixed>
     */
    public function cancel(string $id, string $reason): array
    {
        if (trim($reason) === '') {
            throw new DomainProblem('reason-required', 'Say why the event is cancelled');
        }
        TenantDB::transaction(function () use ($id, $reason): void {
            $r = $this->row($id, true);
            if (! $this->access->inBranch($r['branchId'])) {
                throw new NotFoundProblem('SchoolEvent', $id);
            }
            if ($r['cancelled']) {
                throw new ConflictProblem('event-cancelled', 'The event was already cancelled');
            }
            foreach ($this->consents($id, null) as $c) {
                if ($c['invoiceId'] !== null && ! $this->finance->cancelCharge($c['invoiceId'], $reason)) {
                    $this->finance->requestRefund($c['invoiceId'], $this->finance->paidMinor($c['invoiceId']), $reason);
                }
            }
            TenantDB::table('addon_events_event')->where('id', $id)->update(['cancelled_at' => Instant::toDb($this->clock->now())]);
            $this->audit->record('events.event.cancel', 'SchoolEvent', $id, after: ['reason' => $reason]);
        });

        return $this->dto($this->row($id, false), []);
    }

    /**
     * Which of the family's children the event is for.
     *
     * @param  Row  $r
     * @param  list<string>  $family
     * @param  array<string, string>  $branches
     * @param  array<string, string>  $classes
     * @return list<string>
     */
    private static function children(array $r, array $family, array $branches, array $classes): array
    {
        return array_values(array_filter($family, static fn (string $s): bool => ($branches[$s] ?? null) === $r['branchId']
            && ($r['classes'] === [] || in_array($classes[$s] ?? null, $r['classes'], true))));
    }

    private function seatsTaken(string $eventId): int
    {
        return TenantDB::table('addon_events_consent')->where('event_id', $eventId)->where('consent', true)->count();
    }

    /**
     * @param  list<string>|null  $students
     * @return list<Consent>
     */
    private function consents(string $eventId, ?array $students): array
    {
        $rows = TenantDB::table('addon_events_consent')->where('event_id', $eventId)->when($students !== null, static fn ($q) => $q->whereIn('student_id', $students))
            ->oldest('answered_at')->get()->all();

        return array_values(array_map(fn (stdClass $c): array => [
            'studentId' => (string) $c->student_id, 'studentName' => null, 'consent' => (bool) $c->consent, 'note' => $c->note === null ? null : (string) $c->note,
            'invoiceId' => $c->invoice_id === null ? null : (string) $c->invoice_id, 'paid' => $c->invoice_id === null ? null : $this->finance->isPaid((string) $c->invoice_id),
            'answeredAt' => Instant::toJson(Instant::fromDb((string) $c->answered_at)),
        ], $rows));
    }

    /**
     * @param  Row  $r
     * @param  list<string>  $children
     * @return array<string, mixed>
     */
    private function dto(array $r, array $children): array
    {
        return [
            'id' => $r['id'], 'branchId' => $r['branchId'], 'kind' => $r['kind'], 'title' => $r['title'], 'description' => $r['description'], 'startsAt' => Instant::toJson($r['startsAt']),
            'endsAt' => $r['endsAt'] === null ? null : Instant::toJson($r['endsAt']), 'location' => $r['location'],
            'fee' => $r['fee'] > 0 ? ['amountMinor' => $r['fee'], 'currency' => $r['currency']] : null, 'requiresConsent' => $r['requiresConsent'],
            'consentDeadline' => $r['deadline'] === null ? null : Instant::toJson($r['deadline']), 'audienceClassIds' => $r['classes'], 'capacity' => $r['capacity'],
            'seatsLeft' => $r['capacity'] === null ? null : max(0, $r['capacity'] - $this->seatsTaken($r['id'])), 'cancelled' => $r['cancelled'],
            'eligibleStudentIds' => $children, 'consents' => $children === [] ? [] : $this->consents($r['id'], $children),
        ];
    }

    /** @return Row */
    private function row(string $id, bool $lock): array
    {
        $q = TenantDB::table('addon_events_event')->where('id', $id);

        return $this->rows($lock ? $q->lockForUpdate() : $q)[0] ?? throw new NotFoundProblem('SchoolEvent', $id);
    }

    /** @return list<Row> */
    private function rows(Builder $q): array
    {
        $at = static fn (mixed $v): ?CarbonImmutable => $v === null ? null : CarbonImmutable::instance(Instant::fromDb((string) $v));

        return array_values(array_map(static function (stdClass $r) use ($at): array {
            $classes = json_decode((string) $r->audience_class_ids, true);

            return [
                'id' => (string) $r->id, 'branchId' => (string) $r->branch_id, 'kind' => (string) $r->kind, 'title' => (array) json_decode((string) $r->title, true),
                'description' => $r->description === null ? null : (array) json_decode((string) $r->description, true), 'startsAt' => CarbonImmutable::instance(Instant::fromDb((string) $r->starts_at)),
                'endsAt' => $at($r->ends_at), 'location' => $r->location === null ? null : (string) $r->location, 'fee' => (int) $r->fee_minor, 'currency' => trim((string) $r->currency),
                'requiresConsent' => (bool) $r->requires_consent, 'deadline' => $at($r->consent_deadline), 'classes' => is_array($classes) ? array_values(array_map(strval(...), $classes)) : [],
                'capacity' => $r->capacity === null ? null : (int) $r->capacity, 'cancelled' => $r->cancelled_at !== null,
            ];
        }, $q->get()->all()));
    }
}
