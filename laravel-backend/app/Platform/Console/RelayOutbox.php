<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\Outbox\OutboxRelay;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * `outbox:relay`: relays batches until the outbox is drained or the time budget is used
 * (scheduled every second; Kotlin polled every `taallam.outbox.poll-interval-ms`).
 */
#[Description('Queue the deliveries of committed outbox events')]
#[Signature('outbox:relay {--batch=200 : rows per transaction} {--max-seconds=50 : stop after this long}')]
final class RelayOutbox extends Command
{
    public function handle(OutboxRelay $relay): int
    {
        if (! (bool) config('taallam.outbox.relay_enabled', true)) {
            return self::SUCCESS;
        }

        $batch = max(1, (int) $this->option('batch'));
        $deadline = microtime(true) + max(1, (int) $this->option('max-seconds'));
        $total = 0;
        do {
            $taken = $relay->relayOnce($batch);
            $total += $taken;
        } while ($taken === $batch && microtime(true) < $deadline);

        $this->info("Relayed {$total} outbox events");

        return self::SUCCESS;
    }
}
