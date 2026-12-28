<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use Illuminate\Support\Facades\DB;
use LogicException;

/** Consumer-side de-duplication (Kotlin `ConsumedEvents`, propagation MANDATORY). */
final class ConsumedEvents
{
    public const string TABLE = 'platform_consumed_event';

    /** True the first time `$consumer` sees the event, in the transaction of its effect. */
    public function markFirstDelivery(string $consumer, string $eventId): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Mark deliveries inside the transaction of the consumer');
        }

        return DB::table(self::TABLE)->insertOrIgnore([
            'consumer' => $consumer,
            'event_id' => $eventId,
            'consumed_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]) === 1;
    }
}
