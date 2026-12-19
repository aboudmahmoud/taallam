<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Gateway;

use App\Platform\Realtime\RealtimeBus;
use App\Platform\Realtime\RealtimeFeed;
use App\Platform\Realtime\Stomp\Frame;
use App\Platform\Realtime\Stomp\FrameException;
use App\Platform\Realtime\Stomp\WebSocket;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * STOMP 1.2 over a plain WebSocket (R23.3, Kotlin `StompConfig` + `StompAuthInterceptor`), in one PHP process
 * with `stream_select`:
 *
 *  - CONNECT carries the REST API's access token (`Authorization: Bearer …`); the role context is resolved exactly as
 *    for a request, and a frame after the token's expiry ends the session with `token-expired`.
 *  - SUBSCRIBE only to the application's own queues ({@see RealtimeApplication::queues()}); a message to a user goes to
 *    every session of theirs here that subscribed to its destination.
 *  - SEND to `/app/…` runs in the session's context; the reply goes to the sender's session only.
 *  - Heart-beats 10 000/10 000 ms; a client silent for twice its interval is dropped.
 *  - Events from other processes arrive through the {@see RealtimeBus}.
 *
 * {@see self::tick()} does one round, so a test can drive the gateway in its own process.
 */
final class StompGateway
{
    private const int READ_CHUNK = 65_536;

    /** @var resource|null */
    private $server;

    /** @var array<int, Connection> by socket id */
    private array $connections = [];

    /** @var array<string, array<int, true>> user id => socket ids */
    private array $byUser = [];

    private ?RealtimeFeed $feed = null;

    private float $nextHeartbeat = 0.0;

    /**
     * @param  list<string>  $origins
     */
    public function __construct(
        private readonly RealtimeApplication $app,
        private readonly RequestAuthenticator $authenticator,
        private readonly TenantContext $context,
        private readonly RealtimeBus $bus,
        private readonly array $origins,
        private readonly string $path = '/ws',
        private readonly int $heartbeatMs = 10_000,
        private readonly int $presenceSeconds = 30,
    ) {}

    /** Opens the listening socket; returns its address (`host:port`, the port chosen by the system for port 0). */
    public function listen(string $host, int $port): string
    {
        $server = stream_socket_server("tcp://{$host}:{$port}", $code, $message);
        if ($server === false) {
            throw new RuntimeException("Cannot listen on {$host}:{$port}: {$message} ({$code})");
        }
        stream_set_blocking($server, false);
        $this->server = $server;
        $this->feed = $this->bus->subscribe($this->app->channels());
        $this->nextHeartbeat = microtime(true) + $this->presenceSeconds;

        return (string) stream_socket_get_name($server, false);
    }

    /** Serves until `$stop()` says so. */
    public function run(Closure $stop, float $wait = 0.2): void
    {
        while (! $stop()) {
            $this->tick($wait);
        }
        $this->close();
    }

    /** One round: accept, read, handle, deliver bus events, write, heart-beats. Waits at most `$wait` seconds for traffic. */
    public function tick(float $wait = 0.0): void
    {
        if ($this->server === null) {
            throw new RuntimeException('The gateway is not listening');
        }
        $read = [$this->server];
        $write = [];
        foreach ($this->connections as $c) {
            $read[] = $c->socket;
            if ($c->out !== '') {
                $write[] = $c->socket;
            }
        }
        $feedStream = $this->feed?->stream();
        if (is_resource($feedStream)) {
            $read[] = $feedStream;
        }
        $except = null;
        $ready = @stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1.0) * 1_000_000));
        if ($ready === false) {
            $read = [];
            $write = [];
        }
        foreach ($read as $socket) {
            if ($socket === $this->server) {
                $this->accept();
            } elseif ($socket !== $feedStream) {
                $this->readFrom($socket);
            }
        }
        $this->pollBus();
        foreach ($this->connections as $c) {
            $this->flush($c);
        }
        $this->keepAlive();
    }

    public function close(): void
    {
        foreach ($this->connections as $c) {
            $this->drop($c);
        }
        if ($this->server !== null) {
            fclose($this->server);
            $this->server = null;
        }
        $this->feed?->close();
        $this->feed = null;
    }

    /** Users with an open session here (for tests and health). */
    public function online(string $userId): int
    {
        $n = 0;
        foreach (array_keys($this->byUser[$userId] ?? []) as $id) {
            $n += count($this->connections[$id]->subscriptions ?? []);
        }

        return $n;
    }

    private function accept(): void
    {
        if ($this->server === null) {
            return;
        }
        $socket = @stream_socket_accept($this->server, 0);
        if ($socket === false) {
            return;
        }
        stream_set_blocking($socket, false);
        $c = new Connection($socket, (string) Str::uuid7());
        $this->connections[(int) $socket] = $c;
    }

    /** @param resource $socket */
    private function readFrom($socket): void
    {
        $c = $this->connections[(int) $socket] ?? null;
        if ($c === null) {
            return;
        }
        $data = @fread($socket, self::READ_CHUNK);
        if ($data === false || ($data === '' && feof($socket))) {
            $this->drop($c);

            return;
        }
        $c->lastIn = microtime(true);
        $c->in .= $data;
        try {
            if (! $c->open) {
                $shake = WebSocket::handshake($c->in, $this->path, $this->origins);
                if ($shake === null) {
                    return;
                }
                $c->out .= $shake['response'];
                if (! $shake['open']) {
                    $c->closing = true;

                    return;
                }
                $c->open = true;
            }
            while (! $c->closing && ($ws = WebSocket::decode($c->in, Frame::MAX_BYTES)) !== null) {
                $this->onWebSocket($c, $ws['fin'], $ws['opcode'], $ws['payload']);
            }
        } catch (FrameException $e) {
            $this->error($c, $e->getMessage());
        }
    }

    private function onWebSocket(Connection $c, bool $fin, int $opcode, string $payload): void
    {
        if ($opcode === WebSocket::CLOSE) {
            $c->out .= WebSocket::encode(substr($payload, 0, 2), WebSocket::CLOSE);
            $c->closing = true;

            return;
        }
        if ($opcode === WebSocket::PING) {
            $c->out .= WebSocket::encode($payload, WebSocket::PONG);

            return;
        }
        if ($opcode === WebSocket::PONG) {
            return;
        }
        if ($opcode === 0x0 ? $c->fragments === null : ! in_array($opcode, [WebSocket::TEXT, WebSocket::BINARY], true) || $c->fragments !== null) {
            throw new FrameException('malformed-frame');
        }
        $c->fragments = ($c->fragments ?? '').$payload;
        if (strlen($c->fragments) > Frame::MAX_BYTES) {
            throw new FrameException('frame-too-large');
        }
        if (! $fin) {
            return;
        }
        $c->stomp .= $c->fragments;
        $c->fragments = null;
        while (! $c->closing && ($frame = Frame::parse($c->stomp)) !== null) {
            if ($frame->command !== '') {
                $this->onFrame($c, $frame);
            }
        }
    }

    private function onFrame(Connection $c, Frame $f): void
    {
        try {
            match ($f->command) {
                'CONNECT', 'STOMP' => $this->connect($c, $f),
                'SUBSCRIBE' => $this->subscribe($c, $f),
                'UNSUBSCRIBE' => $this->unsubscribe($c, $f),
                'SEND' => $this->send($c, $f),
                'DISCONNECT' => $this->disconnect($c, $f),
                'ACK', 'NACK', 'BEGIN', 'COMMIT', 'ABORT' => $this->session($c),
                default => throw new GatewayRefusal('unknown-command'),
            };
            if ($f->command !== 'DISCONNECT' && $f->command !== 'CONNECT' && $f->command !== 'STOMP' && ($receipt = $f->header('receipt')) !== null) {
                $this->frame($c, new Frame('RECEIPT', ['receipt-id' => $receipt]));
            }
        } catch (GatewayRefusal $e) {
            $this->error($c, $e->getMessage(), $f->header('receipt'));
        }
    }

    private function connect(Connection $c, Frame $f): void
    {
        if ($c->session !== null) {
            throw new GatewayRefusal('already-connected');
        }
        $versions = explode(',', $f->header('accept-version') ?? '1.0');
        if (! in_array('1.2', $versions, true) && ! in_array('1.1', $versions, true) && ! in_array('1.0', $versions, true)) {
            throw new GatewayRefusal('unsupported-version');
        }
        $token = $f->header('Authorization') ?? $f->header('authorization');
        if ($token === null || $token === '') {
            throw new GatewayRefusal('unauthenticated');
        }
        $lang = strtolower($f->header('Accept-Language') ?? $f->header('accept-language') ?? '');
        $request = Request::create($this->path, 'GET', server: ['HTTP_AUTHORIZATION' => str_starts_with($token, 'Bearer ') ? $token : "Bearer {$token}"]);
        try {
            $context = $this->authenticator->authenticate($request, 'ws-'.$c->id, str_starts_with($lang, 'en') ? 'en' : 'ar');
        } catch (Throwable) {
            $context = null;
        }
        if ($context?->tenantId === null || $context->userId === null) {
            throw new GatewayRefusal('unauthenticated');
        }
        $session = new GatewaySession($c->id, $context, $context->userId, $context->tenantId, self::expiry($token));
        $this->context->runWith($context, function () use ($session): void {
            $this->app->admit();
            $this->app->connected($session);
        });
        $c->session = $session;
        $this->byUser[$session->userId][(int) $c->socket] = true;
        [$cx, $cy] = array_map(intval(...), explode(',', ($f->header('heart-beat') ?? '0,0').',0'));
        // We send every max(ours, what they want), and expect theirs every max(theirs, ours).
        $c->sendEveryMs = $cy > 0 && $this->heartbeatMs > 0 ? max($cy, $this->heartbeatMs) : 0;
        $c->expectEveryMs = $cx > 0 && $this->heartbeatMs > 0 ? max($cx, $this->heartbeatMs) : 0;
        $this->frame($c, new Frame('CONNECTED', ['version' => in_array('1.2', $versions, true) ? '1.2' : (in_array('1.1', $versions, true) ? '1.1' : '1.0'),
            'heart-beat' => "{$this->heartbeatMs},{$this->heartbeatMs}", 'server' => 'taallam', 'user-name' => $session->userId]));
    }

    private function subscribe(Connection $c, Frame $f): void
    {
        $this->session($c);
        $destination = $f->header('destination') ?? '';
        $id = $f->header('id') ?? '';
        if ($id === '') {
            throw new GatewayRefusal('subscription-id-required');
        }
        if (! in_array($destination, $this->app->queues(), true)) {
            throw new GatewayRefusal('forbidden-destination');
        }
        $c->subscriptions[$id] = $destination;
    }

    private function unsubscribe(Connection $c, Frame $f): void
    {
        $this->session($c);
        unset($c->subscriptions[$f->header('id') ?? '']);
    }

    private function send(Connection $c, Frame $f): void
    {
        $session = $this->session($c);
        $destination = $f->header('destination') ?? '';
        $reply = $this->context->runWith($session->context, function () use ($destination, $f): ?Outbound {
            try {
                return $this->app->receive($destination, $f->body);
            } catch (Throwable $e) {
                return $this->app->failed($e, $destination, $f->body);
            }
        });
        if ($reply !== null) {
            $this->message($c, $reply);
        }
    }

    private function disconnect(Connection $c, Frame $f): void
    {
        $receipt = $f->header('receipt');
        if ($receipt !== null) {
            $this->frame($c, new Frame('RECEIPT', ['receipt-id' => $receipt]));
        }
        $c->closing = true;
    }

    private function session(Connection $c): GatewaySession
    {
        $s = $c->session ?? throw new GatewayRefusal('unauthenticated');
        if (CarbonImmutable::now()->getTimestamp() >= $s->expiresAt) {
            throw new GatewayRefusal('token-expired');
        }

        return $s;
    }

    private function pollBus(): void
    {
        if ($this->feed === null) {
            return;
        }
        try {
            $events = $this->feed->poll();
        } catch (Throwable $e) {
            Log::warning('Realtime bus poll failed: '.$e->getMessage());

            return;
        }
        foreach ($events as $event) {
            try {
                $out = $this->app->deliver($event['channel'], $event['payload'], fn (string $user): bool => isset($this->byUser[$user]));
            } catch (Throwable $e) {
                Log::error('Could not deliver realtime event: '.$e->getMessage());

                continue;
            }
            foreach ($out as $o) {
                foreach (array_keys($this->byUser[$o->userId] ?? []) as $socket) {
                    $this->message($this->connections[$socket], $o);
                }
            }
        }
    }

    private function message(Connection $c, Outbound $o): void
    {
        $subscription = array_search($o->destination, $c->subscriptions, true);
        if ($subscription === false) {
            return;
        }
        $this->frame($c, new Frame('MESSAGE', [
            'destination' => $o->destination, 'subscription' => (string) $subscription, 'message-id' => (string) Str::uuid7(),
            'content-type' => 'application/json',
        ], $o->json));
    }

    private function error(Connection $c, string $code, ?string $receipt = null): void
    {
        $this->frame($c, new Frame('ERROR', ['message' => $code, 'content-type' => 'text/plain', ...($receipt === null ? [] : ['receipt-id' => $receipt])], $code));
        $c->closing = true;
    }

    private function frame(Connection $c, Frame $f): void
    {
        $c->out .= WebSocket::encode($f->encode());
        $c->lastOut = microtime(true);
    }

    private function flush(Connection $c): void
    {
        if ($c->out !== '') {
            $written = @fwrite($c->socket, $c->out);
            if ($written === false) {
                $this->drop($c);

                return;
            }
            $c->out = substr($c->out, $written);
        }
        if ($c->closing && $c->out === '') {
            $this->drop($c);
        }
    }

    private function keepAlive(): void
    {
        $now = microtime(true);
        foreach ($this->connections as $c) {
            if ($c->session === null) {
                if ($now - $c->lastIn > 30) {
                    $this->drop($c);
                }

                continue;
            }
            if ($c->expectEveryMs > 0 && ($now - $c->lastIn) * 1000 > 2 * $c->expectEveryMs) {
                $this->drop($c);

                continue;
            }
            if ($c->sendEveryMs > 0 && ($now - $c->lastOut) * 1000 >= $c->sendEveryMs) {
                $c->out .= WebSocket::encode("\n");
                $c->lastOut = $now;
            }
        }
        if ($now >= $this->nextHeartbeat) {
            $this->nextHeartbeat = $now + $this->presenceSeconds;
            $sessions = [];
            foreach ($this->connections as $c) {
                if ($c->session !== null) {
                    $sessions[] = $c->session;
                }
            }
            try {
                $this->app->heartbeat($sessions);
            } catch (Throwable $e) {
                Log::warning('Realtime heartbeat failed: '.$e->getMessage());
            }
        }
    }

    private function drop(Connection $c): void
    {
        $id = (int) $c->socket;
        if (! isset($this->connections[$id])) {
            return;
        }
        unset($this->connections[$id]);
        $session = $c->session;
        if ($session !== null) {
            unset($this->byUser[$session->userId][$id]);
            if (($this->byUser[$session->userId] ?? []) === []) {
                unset($this->byUser[$session->userId]);
            }
            try {
                $this->context->runWith($session->context, fn () => $this->app->disconnected($session));
            } catch (Throwable $e) {
                Log::warning('Realtime disconnect failed: '.$e->getMessage());
            }
        }
        @fclose($c->socket);
    }

    /** The token's `exp`; the authenticator has verified its signature already. */
    private static function expiry(string $token): int
    {
        $parts = explode('.', preg_replace('/^Bearer\s+/i', '', $token) ?? '');
        $claims = json_decode((string) base64_decode(strtr($parts[1] ?? '', '-_', '+/'), true), true);

        return is_array($claims) && is_int($claims['exp'] ?? null) ? $claims['exp'] : PHP_INT_MAX;
    }
}
