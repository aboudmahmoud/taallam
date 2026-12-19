<?php

declare(strict_types=1);

namespace App\Platform\Realtime;

use Illuminate\Support\Facades\DB;

/**
 * Publishes when the current transaction commits, as PostgreSQL sends `NOTIFY` at commit: nobody hears of a message that
 * was rolled back. Outside a transaction it publishes at once.
 */
final readonly class RealtimePublisher
{
    public function __construct(private RealtimeBus $bus) {}

    /** @param array<string, mixed> $payload */
    public function publishAfterCommit(string $channel, array $payload): void
    {
        DB::afterCommit(fn () => $this->bus->publish($channel, $payload));
    }
}
