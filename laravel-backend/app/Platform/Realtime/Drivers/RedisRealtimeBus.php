<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Drivers;

use App\Platform\Realtime\RealtimeBus;
use App\Platform\Realtime\RealtimeFeed;
use Closure;

/**
 * The realtime bus on Redis pub/sub (`taallam.realtime.bus = redis`): publishers PUBLISH through the application's Redis
 * connection, each gateway holds a SUBSCRIBE connection of its own that its event loop waits on. As with PostgreSQL
 * NOTIFY, an event published while a gateway is cut off from Redis is not replayed; offline members still get pushes.
 */
final readonly class RedisRealtimeBus implements RealtimeBus
{
    /**
     * @param  Closure(string, string): mixed  $publish  PUBLISH channel message
     */
    public function __construct(private Closure $publish, private string $host, private int $port, private ?string $username = null, private ?string $password = null) {}

    public function publish(string $channel, array $payload): void
    {
        ($this->publish)($channel, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function subscribe(array $channels): RealtimeFeed
    {
        return new RedisRealtimeFeed($channels, $this->host, $this->port, $this->username, $this->password);
    }
}
