<?php

declare(strict_types=1);

namespace App\Platform\Realtime;

/**
 * Hands realtime events to every gateway instance (Kotlin: PostgreSQL `NOTIFY`, ADR-0019). Payloads carry ids only;
 * listeners load the rest. Pluggable: the driver is `taallam.realtime.bus`.
 */
interface RealtimeBus
{
    /** @param array<string, mixed> $payload */
    public function publish(string $channel, array $payload): void;
}
