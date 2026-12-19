<?php

declare(strict_types=1);

namespace App\Platform\Realtime;

/** No gateway listens: events are dropped (offline members still get their push notifications). */
final class NullRealtimeBus implements RealtimeBus
{
    public function publish(string $channel, array $payload): void {}
}
