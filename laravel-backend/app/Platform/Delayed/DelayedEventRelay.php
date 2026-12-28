<?php

declare(strict_types=1);

namespace App\Platform\Delayed;

use App\Platform\Outbox\OutboxWriter;
use App\Platform\Time\Instant;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Moves due delayed events into the outbox (Kotlin `DelayedEventRelay`). Rows are claimed with
 * `FOR UPDATE SKIP LOCKED`, so several instances may run; each released row becomes a new
 * outbox event (new id, occurred at the release time) and is marked RELEASED in the same
 * transaction: released once.
 */
final class DelayedEventRelay
{
    public const int BATCH = 500;

    /** Releases every event due at `$now`; returns how many. */
    public function releaseDue(DateTimeInterface $now): int
    {
        $at = Instant::toDb($now);

        return DB::transaction(function () use ($at): int {
            $rows = DB::table(DelayedEvents::TABLE)
                ->where('status', 'PENDING')
                ->where('due_at', '<=', $at)
                ->oldest('due_at')
                ->limit(self::BATCH)
                ->lock('for update skip locked')
                ->get(['id', 'tenant_id', 'aggregate_type', 'aggregate_id', 'event_type', 'payload']);

            foreach ($rows as $row) {
                DB::table(OutboxWriter::TABLE)->insert([
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $row->tenant_id,
                    'aggregate_type' => $row->aggregate_type,
                    'aggregate_id' => $row->aggregate_id,
                    'event_type' => $row->event_type,
                    'payload' => $row->payload,
                    'occurred_at' => $at,
                    'attempts' => 0,
                ]);
                DB::table(DelayedEvents::TABLE)->where('id', $row->id)->update(['status' => 'RELEASED', 'released_at' => $at]);
            }

            return $rows->count();
        });
    }
}
