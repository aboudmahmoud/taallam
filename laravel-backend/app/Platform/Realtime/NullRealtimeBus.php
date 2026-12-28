<?php

declare(strict_types=1);

namespace App\Platform\Realtime;

/** No gateway listens: events are dropped (offline members still get their push notifications). */
final class NullRealtimeBus implements RealtimeBus, RealtimeFeed
{
    public function publish(string $channel, array $payload): void {}

    public function subscribe(array $channels): RealtimeFeed
    {
        return $this;
    }

    public function stream(): mixed
    {
        return null;
    }

    public function poll(): array
    {
        return [];
    }

    public function close(): void {}
}
