<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

/**
 * Handles outbox events (Kotlin `@EventListener(OutboxMessage)` + `markFirstDelivery`).
 * Each consumer receives each event once: it runs in the event's tenant, inside a
 * transaction that also records the delivery in `platform_consumed_event`, so a retried
 * or duplicated delivery has no second effect.
 */
interface OutboxConsumer
{
    /** Stable de-duplication name, e.g. `identity.provisioning` (≤ 255 characters). */
    public static function name(): string;

    /** @return list<string> event types handled; `*` for all (projections, rebuilds) */
    public static function eventTypes(): array;

    public function handle(OutboxMessage $message): void;
}
