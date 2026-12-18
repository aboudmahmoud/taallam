<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\Delayed\DelayedEventRelay;
use App\Platform\Time\Instant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** `delayed:release`: moves due delayed events into the outbox (scheduled every 5 seconds). */
#[Description('Move due delayed events into the outbox')]
#[Signature('delayed:release')]
final class ReleaseDelayedEvents extends Command
{
    public function handle(DelayedEventRelay $relay): int
    {
        $total = 0;
        do {
            $released = $relay->releaseDue(Instant::now());
            $total += $released;
        } while ($released === DelayedEventRelay::BATCH);

        $this->info("Released {$total} delayed events");

        return self::SUCCESS;
    }
}
