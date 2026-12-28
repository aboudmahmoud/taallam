<?php

declare(strict_types=1);

namespace App\Modules\Booking\Bookings;

use App\Modules\Booking\Offerings\OfferingService;
use App\Modules\Booking\Support\BookingRow;
use App\Modules\Booking\Support\CheckInSigner;
use App\Modules\Booking\Support\OfferingRow;
use App\Modules\Booking\Support\SessionRow;
use App\Modules\Booking\Support\TutoringAccess;
use App\Modules\Booking\Support\TutoringCalendar;
use App\Modules\Booking\Support\TutoringStore;
use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\FinanceApi;
use App\Modules\Identity\IdentityApi;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\Api\StudentSummary;
use App\Modules\People\PeopleApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Seats (Kotlin `BookingService`, R26.3): a booking holds a seat for 10 minutes until it is paid online, is confirmed at once
 * when paid at the centre or free, and joins the waitlist when the session is full. Every change to a session's seats runs
 * under the session's row lock, so two learners never take the last seat and the waitlist is promoted in order.
 */
final readonly class BookingService
{
    public const array LIVE = ['HELD', 'CONFIRMED', 'WAITLISTED'];

    public function __construct(
        private TutoringStore $store,
        private TutoringAccess $access,
        private TutoringCalendar $calendar,
        private FinanceApi $finance,
        private TutoringFinance $billing,
        private IdentityApi $identity,
        private PeopleApi $people,
        private NotificationApi $notifications,
        private CheckInSigner $signer,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    private static function holdMinutes(): int
    {
        return (int) config('taallam.tutoring.hold_minutes', 10);
    }

    private static function promotionHoldMinutes(): int
    {
        return (int) config('taallam.tutoring.promotion_hold_minutes', 120);
    }

    private static function checkInOpensMinutes(): int
    {
        return (int) config('taallam.tutoring.check_in_opens_minutes', 60);
    }

    /**
     * @param  \Closure(Builder): mixed  $where
     * @return list<BookingRow>
     */
    public function rows(\Closure $where): array
    {
        $q = TenantDB::table('booking_booking')->whereNull('deleted_at');
        $where($q);

        return array_values(array_map(self::row(...), $q->get()->all()));
    }

    private static function row(stdClass $r): BookingRow
    {
        $opt = static fn (mixed $v): ?string => $v === null ? null : (string) $v;

        return new BookingRow(
            (string) $r->id, (string) $r->package_id, (string) $r->session_id, (string) $r->offering_id, (string) $r->learner_id, (string) $r->learner_type,
            $opt($r->booked_by), (string) $r->status, (string) $r->pay_at, TutoringStore::time($r->hold_expires_at), TutoringStore::time($r->waitlisted_at),
            $opt($r->invoice_id), (int) $r->price_minor, trim((string) $r->currency), (int) $r->share_minor, (int) $r->refund_minor, $opt($r->cancel_reason),
            TutoringStore::time($r->created_at) ?? CarbonImmutable::now(),
        );
    }

    private function booking(string $id): BookingRow
    {
        return $this->rows(static fn (Builder $q): Builder => $q->where('id', $id))[0] ?? throw new NotFoundProblem('Booking', $id);
    }

    private function offering(string $id): OfferingRow
    {
        return $this->store->offering($id) ?? throw new NotFoundProblem('TutoringOffering', $id);
    }

    private function sessionOf(string $id): SessionRow
    {
        return $this->store->session($id) ?? throw new NotFoundProblem('TutoringSession', $id);
    }

    private function userOrNull(): ?string
    {
        return $this->context->require()->userId;
    }

    // ---- booking ----

    /**
     * @param  array{sessionId: string, offeringId: string|null, learnerId: string|null, payAt: string|null}  $b
     * @return array<string, mixed>
     */
    public function book(array $b, ?string $idempotencyKey): array
    {
        $key = trim($idempotencyKey ?? '');
        if ($key === '') {
            throw new DomainProblem('idempotency-key-required', 'Send an Idempotency-Key header');
        }

        return TenantDB::transaction(function () use ($b, $key): array {
            $user = $this->context->require()->requireUser();
            $previous = $this->rows(static fn (Builder $q): Builder => $q->where('idempotency_key', $key));
            if ($previous !== []) {
                if (array_any($previous, static fn (BookingRow $r): bool => $r->bookedBy !== $user)) {
                    throw new ConflictProblem('idempotency-key-reused', 'This Idempotency-Key was used for another booking');
                }
                $same = array_values(array_filter($previous, static fn (BookingRow $r): bool => $r->sessionId === $b['sessionId']));

                return $this->dto($same[0] ?? $previous[0]);
            }
            $payAt = $b['payAt'] ?? 'ONLINE';
            if (! in_array($payAt, ['ONLINE', 'CENTER'], true)) {
                throw new DomainProblem('invalid-pay-at', 'payAt is ONLINE or CENTER');
            }
            $first = $this->store->lockSession($b['sessionId']) ?? throw new NotFoundProblem('TutoringSession', $b['sessionId']);
            $o = $this->store->offering($first->offeringId) ?? throw new NotFoundProblem('TutoringSession', $b['sessionId']);
            if ($b['offeringId'] !== null && $b['offeringId'] !== $o->id) {
                throw new DomainProblem('offering-mismatch', 'The session belongs to another offering');
            }
            [$learnerId, $type] = $this->access->learnerFor($b['learnerId'], $o->branchId);
            $now = $this->calendar->now();
            if ($o->status !== 'ACTIVE' || $first->status !== 'SCHEDULED' || ! $first->startsAt->isAfter($now)) {
                throw new DomainProblem('session-closed', 'This session is no longer open for booking');
            }
            if ($type === 'EXTERNAL') {
                if (! $o->openToExternal) {
                    throw new DomainProblem('not-open-to-external', "This offering is for the school's own students");
                }
                $learner = $this->access->external($learnerId) ?? throw new NotFoundProblem('Learner', $learnerId);
                if ($learner->isMinor($this->calendar->today()) && ! ($learner->guardianConsentId !== null && $this->identity->hasConsent($learner->userId, 'TUTORING'))) {
                    throw new DomainProblem('guardian-consent-required', 'A guardian must agree before a learner under 18 books');
                }
                // Finance bills the learner in the branch they now study at, so that branch's cashier sees the invoice.
                TenantDB::table('booking_external_learner')->where('id', $learnerId)->where('home_branch_id', '<>', $o->branchId)->update(['home_branch_id' => $o->branchId]);
            }
            // A monthly package books the rest of the session's month; a per-session offering books one session.
            if ($o->pricing === 'MONTHLY') {
                [, $end] = $this->calendar->monthRange($this->calendar->month($first->startsAt));
                $sessions = $this->store->sessions(static fn (Builder $q): Builder => $q->where('offering_id', $o->id)->where('status', 'SCHEDULED')
                    ->where('starts_at', '>=', Instant::toDb($first->startsAt))->where('starts_at', '<', Instant::toDb($end)));
                foreach ($sessions as $s) {
                    if ($s->id !== $first->id) {
                        $this->store->lockSession($s->id);
                    }
                }
            } else {
                $sessions = [$first];
            }
            $sessionIds = array_map(static fn (SessionRow $s): string => $s->id, $sessions);
            $already = $this->rows(static fn (Builder $q): Builder => $q->where('learner_id', $learnerId)->whereIn('status', self::LIVE)->whereIn('session_id', $sessionIds));
            if ($already !== []) {
                throw new ConflictProblem('already-booked', 'The learner already has a seat or a waitlist place in this session', ['bookingId' => $already[0]->id]);
            }
            $seats = array_all($sessions, fn (SessionRow $s): bool => $this->store->waitlisted($s->id) === 0 && $this->store->taken($s->id, $now) < $o->capacity);
            $packageId = (string) Str::uuid7();
            $prices = self::split($o->priceMinor, count($sessions));
            $status = match (true) {
                ! $seats => 'WAITLISTED',
                $o->priceMinor === 0 || $payAt === 'CENTER' => 'CONFIRMED',
                default => 'HELD',
            };
            $hold = $status === 'HELD' ? $now->addMinutes(self::holdMinutes()) : null;
            $invoice = $status !== 'WAITLISTED' ? $this->charge($o, $packageId, $learnerId, $first) : null;
            $at = Instant::toDb($now);
            foreach ($sessions as $i => $s) {
                TenantDB::insert('booking_booking', [
                    'id' => (string) Str::uuid7(), 'package_id' => $packageId, 'session_id' => $s->id, 'offering_id' => $o->id, 'learner_id' => $learnerId,
                    'learner_type' => $type, 'booked_by' => $user, 'status' => $status, 'pay_at' => $payAt, 'hold_expires_at' => $hold === null ? null : Instant::toDb($hold),
                    'waitlisted_at' => $status === 'WAITLISTED' ? $at : null, 'invoice_id' => $invoice, 'price_minor' => $prices[$i], 'currency' => $o->currency,
                    'share_minor' => self::share($prices[$i], $o->sharePct), 'idempotency_key' => $key, 'created_at' => $at, 'created_by' => $user, 'updated_at' => $at,
                    'updated_by' => $user,
                ]);
            }
            $mine = $this->rows(static fn (Builder $q): Builder => $q->where('package_id', $packageId)->where('session_id', $first->id))[0];
            $this->audit->record('tutoring.booking.create', 'Booking', $mine->id, after: ['status' => $status, 'sessions' => count($sessions), 'learnerType' => $type]);

            return $this->dto($mine);
        });
    }

    private function charge(OfferingRow $o, string $packageId, string $learnerId, SessionRow $first): ?string
    {
        if ($o->priceMinor === 0) {
            return null;
        }

        return $this->billing->charge(new ChargeRequest($learnerId, 'TUTORING', $o->title, $o->priceMinor, $o->currency, $this->calendar->dateOf($first->startsAt), "tutoring:{$packageId}"));
    }

    /**
     * Splits a package price over its sessions; the first sessions take the remainder so the parts add up.
     *
     * @return list<int>
     */
    public static function split(int $total, int $n): array
    {
        return array_map(static fn (int $i): int => intdiv($total, $n) + ($i < $total % $n ? 1 : 0), range(0, $n - 1));
    }

    public static function share(int $price, string $pct): int
    {
        return self::percent($price, $pct);
    }

    private static function percent(int $minor, string $pct): int
    {
        return BigDecimal::of($minor)->multipliedBy($pct)->dividedBy(100, 0, RoundingMode::HalfUp)->toInt();
    }

    // ---- waitlist ----

    /**
     * Fills free seats of `$sessionId` from its waitlist, oldest first; a package is promoted only when every one of its
     * sessions has a seat. Promoted learners get a longer hold to pay, and a notification. The caller holds the session lock.
     */
    public function promote(string $sessionId): int
    {
        $s = $this->store->session($sessionId);
        $o = $s === null ? null : $this->store->offering($s->offeringId);
        $now = $this->calendar->now();
        if ($s === null || $o === null || $s->status !== 'SCHEDULED' || ! $s->startsAt->isAfter($now)) {
            return 0;
        }
        $promoted = 0;
        $packages = TenantDB::table('booking_booking')->where('session_id', $sessionId)->where('status', 'WAITLISTED')->whereNull('deleted_at')
            ->oldest('waitlisted_at')->oldest()->orderBy('id')->pluck('package_id')->map(static fn (mixed $p): string => (string) $p)->all();
        foreach ($packages as $p) {
            if ($this->store->taken($sessionId, $now) >= $o->capacity) {
                break;
            }
            $rows = $this->rows(static fn (Builder $q): Builder => $q->where('package_id', $p)->where('status', 'WAITLISTED'));
            $others = array_values(array_filter(array_map(static fn (BookingRow $r): string => $r->sessionId, $rows), static fn (string $id): bool => $id !== $sessionId));
            sort($others);
            foreach ($others as $other) {
                $this->store->lockSession($other);
            }
            if (array_any($others, fn (string $id): bool => $this->store->taken($id, $now) >= $o->capacity)) {
                continue;
            }
            $starts = [];
            foreach ($rows as $r) {
                $starts[$r->id] = $this->sessionOf($r->sessionId);
            }
            usort($rows, static fn (BookingRow $a, BookingRow $b): int => $starts[$a->id]->startsAt <=> $starts[$b->id]->startsAt);
            $first = $rows[0];
            $firstSession = $starts[$first->id];
            $status = $o->priceMinor === 0 || $first->payAt === 'CENTER' ? 'CONFIRMED' : 'HELD';
            $hold = $status === 'HELD' ? $now->addMinutes(self::promotionHoldMinutes())->min($firstSession->startsAt) : null;
            $invoice = $o->priceMinor === 0 ? null : $this->billing->charge(new ChargeRequest(
                $first->learnerId, 'TUTORING', $o->title, array_sum(array_map(static fn (BookingRow $r): int => $r->priceMinor, $rows)), $o->currency,
                $this->calendar->dateOf($firstSession->startsAt), "tutoring:{$p}",
            ));
            TenantDB::table('booking_booking')->where('package_id', $p)->where('status', 'WAITLISTED')->update([
                'status' => $status, 'hold_expires_at' => $hold === null ? null : Instant::toDb($hold), 'promoted_at' => Instant::toDb($now), 'invoice_id' => $invoice,
                'version' => new Expression('version + 1'), 'updated_at' => Instant::toDb($now),
            ]);
            $promoted++;
            $this->audit->record('tutoring.booking.promote', 'Booking', $first->id, after: ['status' => $status]);
            $this->notify($first, $o, $firstSession, 'tutoring.waitlist-promoted', ['holdUntil' => $hold === null ? '' : $this->calendar->label($hold, 'ar')]);
        }

        return $promoted;
    }

    // ---- cancellation ----

    /**
     * Cancels a booking (the whole package's sessions that have not started) under the offering's policy (R26.4): a full
     * refund up to `fullRefundHoursBefore` the first remaining session, a partial one up to `partialRefundHoursBefore`,
     * none after. Paid money is refunded through a finance reversal; an unpaid invoice is voided.
     *
     * @return array<string, mixed>
     */
    public function cancel(string $id): array
    {
        return TenantDB::transaction(function () use ($id): array {
            $b = $this->booking($id);
            $o = $this->offering($b->offeringId);
            $own = $this->access->ownLearners();
            if ($own !== null) {
                if (! in_array($b->learnerId, $own, true)) {
                    throw new NotFoundProblem('Booking', $id);
                }
            } else {
                $this->access->requireStaffOf($o->branchId);
            }
            $now = $this->calendar->now();
            $pkg = $this->rows(static fn (Builder $q): Builder => $q->where('package_id', $b->packageId));
            $this->lockAll($pkg);
            $starts = [];
            foreach ($pkg as $r) {
                $starts[$r->sessionId] = $this->sessionOf($r->sessionId)->startsAt;
            }
            $open = array_values(array_filter(
                $this->rows(static fn (Builder $q): Builder => $q->where('package_id', $b->packageId)->whereIn('status', self::LIVE)),
                static fn (BookingRow $r): bool => $starts[$r->sessionId]->isAfter($now),
            ));
            if ($open === []) {
                if ($b->status === 'CANCELLED') {
                    return $this->dto($b);
                }
                throw new DomainProblem('too-late', 'The session has started; it can no longer be cancelled');
            }
            $firstStart = min(array_map(static fn (BookingRow $r): CarbonImmutable => $starts[$r->sessionId], $open));
            $hours = $now->diffInMinutes($firstStart) / 60.0;
            $pct = match (true) {
                $hours >= $o->fullRefundHours => '100',
                $hours >= $o->partialRefundHours => $o->partialRefundPct,
                default => '0',
            };
            $label = (string) BigDecimal::of($pct)->strippedOfTrailingZeros();
            $refunds = $this->settle($open, $pct, $own !== null ? 'LEARNER' : 'STAFF', "Tutoring booking cancelled ({$label}%)");
            foreach (array_values(array_unique(array_map(static fn (BookingRow $r): string => $r->sessionId, $open))) as $sessionId) {
                $this->promote($sessionId);
            }
            $this->audit->record('tutoring.booking.cancel', 'Booking', $id, after: ['sessions' => count($open), 'refundPct' => $label, 'refund' => $refunds]);

            return $this->dto($this->booking($id));
        });
    }

    /** @param list<BookingRow> $rows locks their sessions, in id order */
    private function lockAll(array $rows): void
    {
        $ids = array_values(array_unique(array_map(static fn (BookingRow $r): string => $r->sessionId, $rows)));
        sort($ids);
        foreach ($ids as $id) {
            $this->store->lockSession($id);
        }
    }

    /**
     * Marks `$open` rows of one package cancelled with `$reason` and refunds `$pct` percent of their price from what was paid
     * (never more). Voids the invoice when nothing was paid and no seat of the package remains. Returns the refund.
     *
     * @param  list<BookingRow>  $open
     */
    private function settle(array $open, string $pct, string $reason, string $note): int
    {
        if ($open === []) {
            return 0;
        }
        $now = Instant::toDb($this->calendar->now());
        $invoice = $open[0]->invoiceId;
        $paid = $invoice === null ? 0 : $this->billing->paidMinor($invoice);
        $wanted = [];
        foreach ($open as $r) {
            if ($r->status !== 'WAITLISTED') {
                $wanted[$r->id] = self::percent($r->priceMinor, $pct);
            }
        }
        $left = min($paid, array_sum($wanted));
        $total = $left;
        $user = $this->userOrNull();
        foreach ($open as $r) {
            $give = min($left, $wanted[$r->id] ?? 0);
            $left -= $give;
            TenantDB::table('booking_booking')->where('id', $r->id)->update([
                'status' => 'CANCELLED', 'cancel_reason' => $reason, 'cancelled_at' => $now, 'refund_minor' => $give, 'hold_expires_at' => null,
                'version' => new Expression('version + 1'), 'updated_at' => $now, 'updated_by' => $user,
            ]);
        }
        if ($invoice !== null) {
            if ($total > 0) {
                $this->finance->requestRefund($invoice, $total, $note);
            }
            $remaining = $this->rows(static fn (Builder $q): Builder => $q->where('package_id', $open[0]->packageId)->where('status', '<>', 'CANCELLED'));
            if ($paid === 0 && $remaining === []) {
                $this->billing->cancelCharge($invoice, $note);
            }
        }

        return $total;
    }

    /**
     * Cancels a session for everyone booked (staff): full refunds, the waitlist cleared, learners notified.
     *
     * @return array<string, mixed>
     */
    public function cancelSession(string $sessionId): array
    {
        return TenantDB::transaction(function () use ($sessionId): array {
            $s = $this->store->lockSession($sessionId) ?? throw new NotFoundProblem('TutoringSession', $sessionId);
            $o = $this->offering($s->offeringId);
            $this->access->requireStaffOf($o->branchId);
            if ($s->status === 'CANCELLED') {
                return OfferingService::sessionDto($s, $s->onlineUrl, 0, 0);
            }
            $now = $this->calendar->now();
            if ($s->status !== 'SCHEDULED' || ! $s->startsAt->isAfter($now)) {
                throw new DomainProblem('session-closed', 'Only upcoming sessions can be cancelled');
            }
            TenantDB::table('booking_session')->where('id', $sessionId)->update([
                'status' => 'CANCELLED', 'version' => new Expression('version + 1'), 'updated_at' => Instant::toDb($now), 'updated_by' => $this->userOrNull(),
            ]);
            $live = $this->rows(static fn (Builder $q): Builder => $q->where('session_id', $sessionId)->whereIn('status', self::LIVE));
            $byPackage = [];
            foreach ($live as $r) {
                $byPackage[$r->packageId][] = $r;
            }
            foreach ($byPackage as $rows) {
                $this->settle($rows, '100', 'SESSION_CANCELLED', 'Tutoring session cancelled');
            }
            foreach ($live as $r) {
                if ($r->status !== 'WAITLISTED') {
                    $this->notify($r, $o, $s, 'tutoring.session-cancelled', []);
                }
            }
            $this->audit->record('tutoring.session.cancel', 'TutoringSession', $sessionId, after: ['bookings' => count($live)]);
            $after = $this->sessionOf($sessionId);

            return OfferingService::sessionDto($after, $after->onlineUrl, 0, 0);
        });
    }

    // ---- payment and check-in ----

    /** A paid invoice confirms its held seats; paid after the hold ran out, the seat comes back if one is free. */
    public function invoicePaid(string $invoiceId): void
    {
        $list = $this->rows(static fn (Builder $q): Builder => $q->where('invoice_id', $invoiceId));
        if ($list === []) {
            return;
        }
        $o = $this->offering($list[0]->offeringId);
        $now = $this->calendar->now();
        $at = Instant::toDb($now);
        $this->lockAll($list);
        $held = array_values(array_filter($list, static fn (BookingRow $r): bool => $r->status === 'HELD'));
        $expired = array_values(array_filter($list, static fn (BookingRow $r): bool => $r->status === 'CANCELLED' && $r->cancelReason === 'HOLD_EXPIRED'));
        $sessions = [];
        foreach ($list as $r) {
            $sessions[$r->sessionId] ??= $this->sessionOf($r->sessionId);
        }
        $earliest = static function (array $rows) use ($sessions): BookingRow {
            usort($rows, static fn (BookingRow $a, BookingRow $b): int => $sessions[$a->sessionId]->startsAt <=> $sessions[$b->sessionId]->startsAt);

            return $rows[0];
        };
        if ($held !== []) {
            TenantDB::table('booking_booking')->where('invoice_id', $invoiceId)->where('status', 'HELD')
                ->update(['status' => 'CONFIRMED', 'hold_expires_at' => null, 'version' => new Expression('version + 1'), 'updated_at' => $at]);
            $first = $earliest($held);
            $this->notify($first, $o, $sessions[$first->sessionId], 'tutoring.booking-confirmed', []);
        } elseif ($expired !== []) {
            $future = array_values(array_filter($expired, static fn (BookingRow $r): bool => $sessions[$r->sessionId]->status === 'SCHEDULED' && $sessions[$r->sessionId]->startsAt->isAfter($now)));
            $free = $future !== [] && count($future) === count($expired) && array_all($future, fn (BookingRow $r): bool => $this->store->taken($r->sessionId, $now) < $o->capacity);
            if ($free) {
                TenantDB::table('booking_booking')->where('invoice_id', $invoiceId)->where('status', 'CANCELLED')->where('cancel_reason', 'HOLD_EXPIRED')->update([
                    'status' => 'CONFIRMED', 'cancel_reason' => null, 'cancelled_at' => null, 'version' => new Expression('version + 1'), 'updated_at' => $at,
                ]);
                $first = $earliest($future);
                $this->notify($first, $o, $sessions[$first->sessionId], 'tutoring.booking-confirmed', []);
            } else {
                TenantDB::table('booking_booking')->where('invoice_id', $invoiceId)->where('cancel_reason', 'HOLD_EXPIRED')
                    ->update(['cancel_reason' => 'PAID_AFTER_EXPIRY', 'version' => new Expression('version + 1'), 'updated_at' => $at]);
                $staff = $this->identity->usersWithRoles(['accountant', 'branch-manager'], $o->branchId);
                if ($staff !== []) {
                    $this->notifications->notify(new NotificationRequest(
                        $staff, 'tutoring.refund-due', NotificationCategory::Tutoring,
                        ['offering.title' => $o->title['ar'], 'learner.name' => array_values($this->names([$expired[0]]))[0] ?? ''],
                        "tutoring:refund-due:{$invoiceId}", payload: ['invoiceId' => $invoiceId],
                    ));
                }
                $this->audit->record('tutoring.booking.paid-after-expiry', 'Booking', $expired[0]->id, after: ['invoiceId' => $invoiceId]);
            }
        }
    }

    /**
     * QR or manual check-in at the door (R26.3); a seat still to be paid at the centre is sent to the cashier first.
     *
     * @return array<string, mixed>
     */
    public function checkIn(?string $bookingId, ?string $qrPayload): array
    {
        return TenantDB::transaction(function () use ($bookingId, $qrPayload): array {
            $qr = $qrPayload !== null && trim($qrPayload) !== '';
            if ($qr) {
                $claims = $this->signer->verify($qrPayload);
                if ($claims['t'] !== $this->context->tenantId()) {
                    throw new DomainProblem('invalid-qr', 'The booking code is not valid');
                }
                $id = $claims['b'];
            } elseif ($bookingId !== null) {
                $id = $bookingId;
            } else {
                throw new DomainProblem('booking-required', 'Scan the booking code or choose the booking');
            }
            $method = $qr ? 'QR' : 'MANUAL';
            $r = $this->booking($id);
            $o = $this->offering($r->offeringId);
            if (! $this->access->seesOffering($o->branchId, $o->teacherId)) {
                throw new NotFoundProblem('Booking', $id);
            }
            $this->store->lockSession($r->sessionId);
            $current = $this->booking($id);
            if ($current->status === 'ATTENDED') {
                return $this->dto($current);
            }
            $s = $this->sessionOf($r->sessionId);
            $now = $this->calendar->now();
            if ($current->status === 'HELD') {
                throw new DomainProblem('payment-due', 'The seat is held until it is paid', ['invoiceId' => $current->invoiceId]);
            }
            if ($current->status !== 'CONFIRMED') {
                throw new DomainProblem('not-checkable', 'This booking is '.strtolower($current->status));
            }
            if ($s->status === 'CANCELLED') {
                throw new DomainProblem('not-checkable', 'The session was cancelled');
            }
            $opens = self::checkInOpensMinutes();
            if ($now->isBefore($s->startsAt->subMinutes($opens)) || $now->isAfter($s->endsAt)) {
                throw new DomainProblem('outside-session', "Check-in opens {$opens} minutes before the session and closes at its end");
            }
            if ($current->invoiceId !== null && ! $this->finance->isPaid($current->invoiceId)) {
                throw new DomainProblem('payment-due', 'Collect the payment before check-in', ['invoiceId' => $current->invoiceId]);
            }
            $user = $this->context->require()->requireUser();
            $at = Instant::toDb($now);
            TenantDB::table('booking_booking')->where('id', $id)->update(['status' => 'ATTENDED', 'version' => new Expression('version + 1'), 'updated_at' => $at, 'updated_by' => $user]);
            TenantDB::insertOrIgnore('booking_check_in', ['booking_id' => $id, 'at' => $at, 'by_user_id' => $user, 'method' => $method]);
            $this->audit->record('tutoring.booking.check-in', 'Booking', $id, after: ['method' => $method]);

            return $this->dto($this->booking($id));
        });
    }

    // ---- sweeps ----

    /** Expires unpaid holds (and promotes the waitlist into the freed seats), then closes sessions that have ended. In a tenant context. */
    public function sweep(): int
    {
        return TenantDB::transaction(function (): int {
            $now = $this->calendar->now();
            $at = Instant::toDb($now);
            $changed = 0;
            $packages = [];
            foreach ($this->rows(static fn (Builder $q): Builder => $q->where('status', 'HELD')->where('hold_expires_at', '<=', $at)) as $r) {
                $packages[$r->packageId][] = $r;
            }
            foreach ($packages as $packageId => $rows) {
                $this->lockAll($rows);
                $invoice = $rows[0]->invoiceId;
                if ($invoice !== null && $this->finance->isPaid($invoice)) {
                    $this->invoicePaid($invoice);

                    continue;
                }
                TenantDB::table('booking_booking')->where('package_id', $packageId)->where('status', 'HELD')->update([
                    'status' => 'CANCELLED', 'cancel_reason' => 'HOLD_EXPIRED', 'cancelled_at' => $at, 'hold_expires_at' => null,
                    'version' => new Expression('version + 1'), 'updated_at' => $at,
                ]);
                if ($invoice !== null && $this->finance->paidMinor($invoice) === 0) {
                    $this->finance->cancelCharge($invoice, 'Tutoring seat hold expired');
                }
                foreach (array_values(array_unique(array_map(static fn (BookingRow $r): string => $r->sessionId, $rows))) as $sessionId) {
                    $this->promote($sessionId);
                }
                $changed += count($rows);
            }
            foreach ($this->store->sessions(static fn (Builder $q): Builder => $q->where('status', 'SCHEDULED')->where('ends_at', '<=', $at)) as $s) {
                $this->store->lockSession($s->id);
                TenantDB::table('booking_session')->where('id', $s->id)->update(['status' => 'COMPLETED', 'version' => new Expression('version + 1'), 'updated_at' => $at]);
                $changed += TenantDB::table('booking_booking')->where('session_id', $s->id)->where('status', 'CONFIRMED')
                    ->update(['status' => 'NO_SHOW', 'version' => new Expression('version + 1'), 'updated_at' => $at]);
                $changed += TenantDB::table('booking_booking')->where('session_id', $s->id)->whereIn('status', ['HELD', 'WAITLISTED'])->update([
                    'status' => 'CANCELLED', 'cancel_reason' => 'SESSION_ENDED', 'cancelled_at' => $at, 'hold_expires_at' => null,
                    'version' => new Expression('version + 1'), 'updated_at' => $at,
                ]);
            }
            if ($changed > 0) {
                Log::debug("Tutoring sweep changed {$changed} bookings");
            }

            return $changed;
        });
    }

    // ---- reads ----

    /** @return list<array<string, mixed>> */
    public function list(?string $sessionId, ?bool $mine): array
    {
        $own = $this->access->ownLearners();
        if ($sessionId !== null) {
            $s = $this->sessionOf($sessionId);
            $o = $this->offering($s->offeringId);
            if ($own !== null || $mine === true) {
                $ids = $own ?? [];
                $list = $ids === [] ? [] : $this->rows(static fn (Builder $q): Builder => $q->where('session_id', $sessionId)->whereIn('learner_id', $ids));
            } elseif ($this->access->seesOffering($o->branchId, $o->teacherId)) {
                $list = $this->rows(static fn (Builder $q): Builder => $q->where('session_id', $sessionId)->oldest()->orderBy('id'));
            } else {
                throw new NotFoundProblem('TutoringSession', $sessionId);
            }
        } elseif ($own !== null) {
            $list = $own === [] ? [] : $this->rows(static fn (Builder $q): Builder => $q->whereIn('learner_id', $own)->latest()->orderByDesc('id')->limit(500));
        } elseif ($mine === true) {
            $list = [];
        } else {
            $since = Instant::toDb($this->calendar->now()->subDays(90));
            $seen = [];
            $list = array_slice(array_values(array_filter(
                $this->rows(static fn (Builder $q): Builder => $q->where('created_at', '>=', $since)->latest()->orderByDesc('id')->limit(2000)),
                function (BookingRow $r) use (&$seen): bool {
                    if (! array_key_exists($r->offeringId, $seen)) {
                        $o = $this->store->offering($r->offeringId);
                        $seen[$r->offeringId] = $o !== null && $this->access->seesOffering($o->branchId, $o->teacherId);
                    }

                    return $seen[$r->offeringId];
                },
            )), 0, 500);
        }

        return $this->dtos($list);
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $b = $this->booking($id);
        $own = $this->access->ownLearners();
        $o = $this->offering($b->offeringId);
        if ($own !== null ? ! in_array($b->learnerId, $own, true) : ! $this->access->seesOffering($o->branchId, $o->teacherId)) {
            throw new NotFoundProblem('Booking', $id);
        }

        return $this->dto($b);
    }

    /** @return array<string, mixed> */
    public function dto(BookingRow $b): array
    {
        return $this->dtos([$b])[0];
    }

    /**
     * @param  list<BookingRow>  $list
     * @return array<string, string> learner id => name
     */
    private function names(array $list): array
    {
        $out = [];
        foreach ($list as $r) {
            if ($r->learnerType === 'EXTERNAL' && ! isset($out[$r->learnerId])) {
                $l = $this->access->external($r->learnerId);
                if ($l !== null) {
                    $out[$r->learnerId] = $l->fullName;
                }
            }
        }
        $students = array_values(array_unique(array_map(static fn (BookingRow $r): string => $r->learnerId, array_filter($list, static fn (BookingRow $r): bool => $r->learnerType === 'STUDENT'))));
        if ($students !== []) {
            foreach ($this->people->studentSummaries($students) as $s) {
                /** @var StudentSummary $s */
                $out[$s->id] = (string) ($s->fullName['ar'] ?? '');
            }
        }

        return $out;
    }

    /**
     * @param  list<BookingRow>  $list
     * @return list<array<string, mixed>>
     */
    public function dtos(array $list): array
    {
        if ($list === []) {
            return [];
        }
        $names = $this->names($list);
        $offerings = [];
        $sessions = [];
        $paid = [];
        $sizes = [];
        foreach ($list as $b) {
            $offerings[$b->offeringId] ??= $this->offering($b->offeringId);
            $sessions[$b->sessionId] ??= $this->sessionOf($b->sessionId);
            if ($b->invoiceId !== null) {
                $paid[$b->invoiceId] ??= $this->finance->isPaid($b->invoiceId);
            }
            $sizes[$b->packageId] ??= TenantDB::table('booking_booking')->where('package_id', $b->packageId)->count();
        }
        $tenant = $this->context->tenantId();

        return array_map(function (BookingRow $b) use ($names, $offerings, $sessions, $paid, $sizes, $tenant): array {
            $s = $sessions[$b->sessionId];
            $o = $offerings[$b->offeringId];
            $position = null;
            if ($b->status === 'WAITLISTED' && $b->waitlistedAt !== null) {
                $position = TenantDB::table('booking_booking')->where('session_id', $b->sessionId)->where('status', 'WAITLISTED')->whereNull('deleted_at')
                    ->whereRaw('(waitlisted_at, created_at, id) < (?, ?, ?)', [Instant::toDb($b->waitlistedAt), Instant::toDb($b->createdAt), $b->id])->count() + 1;
            }
            $live = $b->status === 'CONFIRMED' || $b->status === 'ATTENDED';
            $money = static fn (int $minor): array => ['amountMinor' => $minor, 'currency' => $b->currency];

            return [
                'id' => $b->id, 'sessionId' => $b->sessionId, 'offeringId' => $b->offeringId, 'learnerId' => $b->learnerId, 'learnerType' => $b->learnerType,
                'learnerName' => $names[$b->learnerId] ?? null, 'status' => $b->status, 'payAt' => $b->payAt,
                'holdExpiresAt' => $b->holdExpiresAt === null ? null : Instant::toJson($b->holdExpiresAt), 'waitlistPosition' => $position, 'invoiceId' => $b->invoiceId,
                'price' => $money($b->priceMinor), 'paid' => $b->invoiceId === null ? $b->priceMinor === 0 : $paid[$b->invoiceId],
                'checkInQr' => $live ? $this->signer->sign($tenant, $b->id) : null, 'refund' => $b->status === 'CANCELLED' ? $money($b->refundMinor) : null,
                'cancelReason' => $b->cancelReason, 'offeringTitle' => $o->title, 'sessionStartsAt' => Instant::toJson($s->startsAt), 'sessionEndsAt' => Instant::toJson($s->endsAt),
                'onlineUrl' => $live ? $s->onlineUrl : null, 'packageSessions' => $sizes[$b->packageId],
            ];
        }, $list);
    }

    // ---- notifications ----

    /**
     * Accounts to tell about a learner's booking: the learner (and guardian) for external learners; student and guardians otherwise.
     *
     * @return list<string>
     */
    public function learnerUsers(string $learnerId, string $type): array
    {
        if ($type === 'EXTERNAL') {
            $l = $this->access->external($learnerId);

            return $l === null ? [] : array_values(array_unique(array_filter([$l->userId, $l->guardianUserId], is_string(...))));
        }
        $student = $this->people->studentUsers([$learnerId])[$learnerId] ?? null;

        return array_values(array_unique([...($student === null ? [] : [$student]), ...($this->people->guardianUsers([$learnerId])[$learnerId] ?? [])]));
    }

    /** @param array<string, string> $extra */
    private function notify(BookingRow $b, OfferingRow $o, SessionRow $s, string $event, array $extra): void
    {
        $users = $this->learnerUsers($b->learnerId, $b->learnerType);
        if ($users === []) {
            return;
        }
        try {
            $minute = intdiv($this->calendar->now()->getTimestamp(), 60);
            $this->notifications->notify(new NotificationRequest(
                $users, $event, NotificationCategory::Tutoring,
                ['offering.title' => $o->title['ar'], 'session.startsAt' => $this->calendar->label($s->startsAt, 'ar'), ...$extra],
                "{$event}:{$b->packageId}:{$b->sessionId}:{$minute}", deepLink: "taallam://tutoring/bookings/{$b->id}",
                payload: ['bookingId' => $b->id, 'sessionId' => $s->id],
            ));
        } catch (Throwable $e) {
            Log::warning("Tutoring notification {$event} failed: ".$e->getMessage());
        }
    }
}
