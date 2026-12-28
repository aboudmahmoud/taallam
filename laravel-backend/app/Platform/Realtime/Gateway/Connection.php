<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Gateway;

/** One client socket of the {@see StompGateway}: buffers, the WebSocket and STOMP state, its session. */
final class Connection
{
    public string $in = '';

    public string $out = '';

    public bool $open = false;

    public bool $closing = false;

    public ?string $fragments = null;

    public string $stomp = '';

    public ?GatewaySession $session = null;

    /** @var array<string, string> subscription id => destination */
    public array $subscriptions = [];

    public float $lastIn;

    public float $lastOut;

    public int $sendEveryMs = 0;

    public int $expectEveryMs = 0;

    /** @param resource $socket */
    public function __construct(public $socket, public readonly string $id)
    {
        $this->lastIn = microtime(true);
        $this->lastOut = microtime(true);
    }
}
