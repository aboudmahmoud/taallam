<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Modules\Booking\Api\TutoringSessionInfo;
use App\Modules\Booking\Support\TutoringStore;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Database\Query\Expression;

/** Public interface of the booking module for live classes (Kotlin `TutoringSessions`). Call inside a tenant transaction. */
final readonly class BookingApi
{
    public function __construct(private TutoringStore $store) {}

    /** A scheduled session, or null. */
    public function session(string $id): ?TutoringSessionInfo
    {
        $s = $this->store->session($id);
        $o = $s === null ? null : $this->store->offering($s->offeringId);
        if ($s === null || $o === null || $s->status !== 'SCHEDULED') {
            return null;
        }
        $learners = TenantDB::table('booking_booking')->where('session_id', $id)->whereNull('deleted_at')->whereIn('status', ['CONFIRMED', 'ATTENDED'])
            ->pluck('learner_id')->map(static fn (mixed $l): string => (string) $l)->values()->all();
        $learners = array_values($learners);

        return new TutoringSessionInfo($id, $o->branchId, $o->teacherId, $o->title, $s->startsAt, $s->endsAt, $learners);
    }

    /** Sets (or clears) the link learners join through; only learners with a confirmed seat see it. */
    public function setOnlineUrl(string $id, ?string $url): void
    {
        TenantDB::table('booking_session')->where('id', $id)->whereNull('deleted_at')
            ->update(['online_url' => $url, 'version' => new Expression('version + 1'), 'updated_at' => Instant::toDb(Instant::now())]);
    }
}
