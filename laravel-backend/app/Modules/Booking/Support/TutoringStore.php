<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use stdClass;

/** Reads and seat counts shared by offerings, bookings and settlements (Kotlin `TutoringStore`). */
final readonly class TutoringStore
{
    /** Seat statuses that hold a seat (a hold counts while it has not run out). */
    public const array SEATED = ['CONFIRMED', 'ATTENDED', 'NO_SHOW'];

    public function offering(string $id): ?OfferingRow
    {
        $r = TenantDB::table('booking_offering')->where('id', $id)->whereNull('deleted_at')->first();

        return $r === null ? null : self::offeringRow($r);
    }

    /**
     * @param  (Closure(Builder): mixed)|null  $where
     * @return list<OfferingRow> oldest first
     */
    public function offerings(?Closure $where = null): array
    {
        $q = TenantDB::table('booking_offering')->whereNull('deleted_at');
        if ($where !== null) {
            $where($q);
        }

        return array_values(array_map(self::offeringRow(...), $q->oldest('created_at')->orderBy('id')->get()->all()));
    }

    public function session(string $id): ?SessionRow
    {
        $r = TenantDB::table('booking_session')->where('id', $id)->whereNull('deleted_at')->first();

        return $r === null ? null : self::sessionRow($r);
    }

    /** Locks the session row: every change to its seats (book, cancel, promote, expire) runs under this lock. */
    public function lockSession(string $id): ?SessionRow
    {
        $r = TenantDB::table('booking_session')->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();

        return $r === null ? null : self::sessionRow($r);
    }

    /**
     * @param  Closure(Builder): mixed  $where
     * @return list<SessionRow> by start
     */
    public function sessions(Closure $where): array
    {
        $q = TenantDB::table('booking_session')->whereNull('deleted_at');
        $where($q);

        return array_values(array_map(self::sessionRow(...), $q->oldest('starts_at')->orderBy('id')->get()->all()));
    }

    /** Seats taken: confirmed, attended or no-show seats and holds that have not run out yet. */
    public function taken(string $sessionId, DateTimeInterface $now): int
    {
        return TenantDB::table('booking_booking')->where('session_id', $sessionId)->whereNull('deleted_at')
            ->where(static fn (Builder $q): Builder => $q->whereIn('status', self::SEATED)
                ->orWhere(static fn (Builder $h): Builder => $h->where('status', 'HELD')->where('hold_expires_at', '>', Instant::toDb($now))))
            ->count();
    }

    public function waitlisted(string $sessionId): int
    {
        return TenantDB::table('booking_booking')->where('session_id', $sessionId)->where('status', 'WAITLISTED')->whereNull('deleted_at')->count();
    }

    /**
     * @param  list<string>  $sessionIds
     * @return array<string, array{0: int, 1: int}> session id => [seats taken, waitlisted]
     */
    public function seatCounts(array $sessionIds, DateTimeInterface $now): array
    {
        if ($sessionIds === []) {
            return [];
        }
        $at = Instant::toDb($now);
        $rows = TenantDB::table('booking_booking')->whereNull('deleted_at')->whereIn('session_id', $sessionIds)
            ->selectRaw("session_id, sum(case when status in ('CONFIRMED', 'ATTENDED', 'NO_SHOW') or (status = 'HELD' and hold_expires_at > ?) then 1 else 0 end) as taken", [$at])
            ->selectRaw("sum(case when status = 'WAITLISTED' then 1 else 0 end) as waiting")
            ->groupBy('session_id')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->session_id] = [(int) $r->taken, (int) $r->waiting];
        }

        return $out;
    }

    /**
     * @param  array{ar: string, en: string|null}|null  $text
     */
    public static function textJson(?array $text): ?string
    {
        return $text === null ? null : json_encode($text, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array{ar: string, en: string|null}|null */
    public static function text(mixed $stored): ?array
    {
        if (! is_string($stored)) {
            return null;
        }
        $d = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($d)) {
            return null;
        }

        return ['ar' => is_string($d['ar'] ?? null) ? $d['ar'] : '', 'en' => is_string($d['en'] ?? null) ? $d['en'] : null];
    }

    public static function time(mixed $stored): ?CarbonImmutable
    {
        return is_string($stored) ? CarbonImmutable::parse($stored, 'UTC') : null;
    }

    private static function offeringRow(stdClass $r): OfferingRow
    {
        return new OfferingRow(
            (string) $r->id, (string) $r->branch_id, (string) $r->subject_id, $r->grade_node_id === null ? null : (string) $r->grade_node_id, (string) $r->teacher_id,
            self::text($r->title) ?? ['ar' => '', 'en' => null], self::text($r->description), (string) $r->pricing, (int) $r->price_minor, trim((string) $r->currency),
            (int) $r->capacity, (string) $r->teacher_share_pct, (bool) $r->open_to_external, (int) $r->full_refund_hours, (int) $r->partial_refund_hours,
            (string) $r->partial_refund_pct, (string) $r->status, (int) $r->version,
        );
    }

    private static function sessionRow(stdClass $r): SessionRow
    {
        return new SessionRow(
            (string) $r->id, (string) $r->offering_id, CarbonImmutable::parse((string) $r->starts_at, 'UTC'), CarbonImmutable::parse((string) $r->ends_at, 'UTC'),
            $r->room_id === null ? null : (string) $r->room_id, $r->online_url === null ? null : (string) $r->online_url, (string) $r->status,
        );
    }
}
