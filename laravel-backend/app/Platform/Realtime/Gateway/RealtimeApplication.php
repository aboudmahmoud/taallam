<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Gateway;

use Closure;
use Throwable;

/**
 * What the STOMP gateway serves (bound by a module; chat in Taallam). The gateway owns the protocol, the sessions and
 * their context: every method but {@see self::deliver()} and {@see self::heartbeat()} runs inside the session's
 * tenant context.
 */
interface RealtimeApplication
{
    /** @return list<string> the only destinations a session may subscribe to (its own queues) */
    public function queues(): array;

    /** @return list<string> bus channels whose events {@see self::deliver()} turns into messages */
    public function channels(): array;

    /** Checked at CONNECT, after the token: throw a {@see GatewayRefusal} to turn the session away. */
    public function admit(): void;

    /** A SEND to an application destination (`/app/…`): the reply for the sender's own session, if any. */
    public function receive(string $destination, string $body): ?Outbound;

    /** What the sender hears when {@see self::receive()} failed (null: nothing). */
    public function failed(Throwable $e, string $destination, string $body): ?Outbound;

    /**
     * A bus event: the messages for the users connected to this gateway.
     *
     * @param  array<string, mixed>  $payload
     * @param  Closure(string): bool  $connected  whether a user has a session here
     * @return list<Outbound> each with its user
     */
    public function deliver(string $channel, array $payload, Closure $connected): array;

    public function connected(GatewaySession $session): void;

    public function disconnected(GatewaySession $session): void;

    /** @param list<GatewaySession> $sessions every open session of this gateway, now and then */
    public function heartbeat(array $sessions): void;
}
