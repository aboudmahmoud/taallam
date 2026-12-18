<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Time\Instant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves committed events to their consumers (Kotlin `OutboxRelay`): one transaction per batch
 * selects unpublished rows `FOR UPDATE SKIP LOCKED` (so relays may run side by side), queues
 * one {@see DeliverOutboxEvent} per (event, consumer) and marks the row published.
 *
 * With the database queue on the same connection the job rows are inserted in the same
 * transaction: an event is marked published exactly when its deliveries are queued.
 * A failing event gets `attempts + 1` and `last_error`; after 10 attempts it is left alone.
 */
final readonly class OutboxRelay
{
    public const int MAX_ATTEMPTS = 10;

    public function __construct(private OutboxConsumers $consumers) {}

    /** Relays one batch; returns how many rows it took (published or failed). */
    public function relayOnce(int $batchSize = 200): int
    {
        return DB::transaction(function () use ($batchSize): int {
            $rows = DB::table(OutboxWriter::TABLE)
                ->whereNull('published_at')
                ->where('attempts', '<', self::MAX_ATTEMPTS)
                ->oldest('occurred_at')
                ->limit($batchSize)
                ->lock('for update skip locked')
                ->get(['id', 'event_type', 'tenant_id', 'aggregate_type', 'aggregate_id', 'occurred_at', 'payload']);

            foreach ($rows as $row) {
                $message = new OutboxMessage(
                    eventId: (string) $row->id,
                    eventType: (string) $row->event_type,
                    tenantId: (string) $row->tenant_id,
                    aggregateType: (string) $row->aggregate_type,
                    aggregateId: (string) $row->aggregate_id,
                    occurredAt: (string) $row->occurred_at,
                    payload: (string) $row->payload,
                );
                try {
                    foreach ($this->consumers->for($message->eventType) as $consumer) {
                        dispatch(new DeliverOutboxEvent($message, $consumer));
                    }
                    DB::table(OutboxWriter::TABLE)->where('id', $message->eventId)
                        ->update(['published_at' => Instant::toDb(Instant::now())]);
                } catch (Throwable $e) {
                    Log::error('Outbox delivery failed', ['event_type' => $message->eventType, 'event_id' => $message->eventId, 'exception' => $e]);
                    DB::table(OutboxWriter::TABLE)->where('id', $message->eventId)->update([
                        'attempts' => DB::raw('attempts + 1'),
                        'last_error' => mb_substr($e->getMessage(), 0, 500),
                    ]);
                }
            }

            return $rows->count();
        });
    }
}
