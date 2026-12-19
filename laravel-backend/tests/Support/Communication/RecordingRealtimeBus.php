<?php

declare(strict_types=1);

namespace Tests\Support\Communication;

use App\Platform\Realtime\RealtimeBus;
use App\Platform\Realtime\RealtimeFeed;

/** Keeps every published realtime event, for assertions; its feeds hand them out in memory. */
final class RecordingRealtimeBus implements RealtimeBus
{
    /** @var list<array{channel: string, payload: array<string, mixed>}> */
    public array $events = [];

    public static function install(): self
    {
        $bus = new self;
        app()->instance(RealtimeBus::class, $bus);

        return $bus;
    }

    public function publish(string $channel, array $payload): void
    {
        $this->events[] = ['channel' => $channel, 'payload' => $payload];
    }

    public function subscribe(array $channels): RealtimeFeed
    {
        return new RecordingRealtimeFeed($this, $channels);
    }

    /** @return list<string> event types of one conversation, in order */
    public function types(string $conversationId): array
    {
        return array_values(array_map(static fn (array $e): string => (string) $e['payload']['type'],
            array_filter($this->events, static fn (array $e): bool => ($e['payload']['c'] ?? null) === $conversationId)));
    }
}
