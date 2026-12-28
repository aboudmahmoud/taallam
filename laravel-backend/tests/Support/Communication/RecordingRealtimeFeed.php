<?php

declare(strict_types=1);

namespace Tests\Support\Communication;

use App\Platform\Realtime\RealtimeFeed;

/** The events of a {@see RecordingRealtimeBus} published after the feed opened. */
final class RecordingRealtimeFeed implements RealtimeFeed
{
    private int $next;

    /** @param list<string> $channels */
    public function __construct(private readonly RecordingRealtimeBus $bus, private readonly array $channels)
    {
        $this->next = count($bus->events);
    }

    public function stream(): mixed
    {
        return null;
    }

    public function poll(): array
    {
        $out = array_values(array_filter(array_slice($this->bus->events, $this->next), fn (array $e): bool => in_array($e['channel'], $this->channels, true)));
        $this->next = count($this->bus->events);

        return $out;
    }

    public function close(): void {}
}
