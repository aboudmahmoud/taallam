<?php

declare(strict_types=1);

namespace Tests\Support\Communication;

use App\Platform\Realtime\Gateway\StompGateway;
use App\Platform\Realtime\Stomp\Frame;
use App\Platform\Realtime\Stomp\WebSocket;
use Closure;
use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * A STOMP-over-WebSocket client as the web and mobile apps use it (same queues, same frames), for gateways that run in
 * the test's own process: every wait drives all the gateways one round.
 */
final class StompClient
{
    /** @var list<array<string, mixed>> */
    public array $chat = [];

    /** @var list<array<string, mixed>> */
    public array $acks = [];

    /** @var list<array<string, mixed>> */
    public array $errors = [];

    /** @var list<Frame> every frame received, heart-beats aside */
    public array $frames = [];

    public bool $closed = false;

    private string $in = '';

    /** @var list<self> every client of the test, so that waiting on one reads them all */
    private static array $all = [];

    private string $stomp = '';

    /** @var array<string, string> subscription id => queue property */
    private array $subscriptions = [];

    /**
     * @param  resource  $socket
     * @param  list<StompGateway>  $gateways
     */
    private function __construct(private $socket, private readonly array $gateways) {}

    /**
     * Opens the WebSocket (no STOMP yet).
     *
     * @param  list<StompGateway>  $gateways
     * @param  array<string, string>  $headers  extra HTTP headers of the handshake
     */
    public static function open(array $gateways, string $address, array $headers = [], string $path = '/ws'): self
    {
        $socket = stream_socket_client("tcp://{$address}", $code, $message, 5);
        if ($socket === false) {
            throw new RuntimeException("Cannot connect to {$address}: {$message}");
        }
        stream_set_blocking($socket, false);
        $c = new self($socket, $gateways);
        self::$all = [...array_filter(self::$all, static fn (self $o): bool => ! $o->closed && $o->gateways === $gateways), $c];
        $key = base64_encode(random_bytes(16));
        $extra = '';
        foreach ($headers as $name => $value) {
            $extra .= "{$name}: {$value}\r\n";
        }
        $c->write("GET {$path} HTTP/1.1\r\nHost: {$address}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\n"
            ."Sec-WebSocket-Version: 13\r\nSec-WebSocket-Protocol: v12.stomp, v11.stomp\r\n{$extra}\r\n");
        $c->until(static fn (): bool => str_contains($c->in, "\r\n\r\n") || $c->closed);

        return $c;
    }

    /**
     * CONNECT with the access token and subscribe to the three own queues.
     *
     * @param  list<StompGateway>  $gateways
     */
    public static function connect(array $gateways, string $address, string $token): self
    {
        $c = self::open($gateways, $address);
        $c->handshakeStatus() === 101 || Assert::fail('handshake refused: '.$c->in);
        $c->frame(new Frame('CONNECT', ['accept-version' => '1.1,1.2', 'heart-beat' => '10000,10000', 'Authorization' => "Bearer {$token}"]));
        $c->until(static fn (): bool => $c->last('CONNECTED') !== null || $c->last('ERROR') !== null);
        $c->last('CONNECTED') !== null || Assert::fail('not connected: '.($c->last('ERROR')?->header('message') ?? ''));
        foreach (['chat' => '/user/queue/chat', 'acks' => '/user/queue/acks', 'errors' => '/user/queue/errors'] as $property => $queue) {
            $c->subscribe($queue, $property);
        }
        $c->frame(new Frame('SEND', ['destination' => '/app/none', 'receipt' => 'ready']));
        $c->until(static fn (): bool => $c->receipt('ready'));

        return $c;
    }

    public function handshakeStatus(): int
    {
        return preg_match('#^HTTP/1\.1 (\d{3})#', $this->in, $m) === 1 ? (int) $m[1] : 0;
    }

    public function subscribe(string $queue, string $property = 'chat'): void
    {
        $id = 'sub-'.count($this->subscriptions);
        $this->subscriptions[$id] = $property;
        $this->frame(new Frame('SUBSCRIBE', ['id' => $id, 'destination' => $queue]));
    }

    /** @param array<string, mixed> $body */
    public function send(string $destination, array $body): void
    {
        $this->frame(new Frame('SEND', ['destination' => $destination, 'content-type' => 'application/json'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }

    public function frame(Frame $f): void
    {
        $this->write(WebSocket::clientFrame($f->encode()));
    }

    public function raw(string $bytes): void
    {
        $this->write($bytes);
    }

    public function disconnect(): void
    {
        if (! $this->closed) {
            $this->frame(new Frame('DISCONNECT'));
            $this->pump();
            @fclose($this->socket);
            $this->closed = true;
        }
    }

    public function last(string $command): ?Frame
    {
        foreach (array_reverse($this->frames) as $f) {
            if ($f->command === $command) {
                return $f;
            }
        }

        return null;
    }

    public function receipt(string $id): bool
    {
        return array_any($this->frames, fn (Frame $f): bool => $f->command === 'RECEIPT' && $f->header('receipt-id') === $id);
    }

    /** @return list<array<string, mixed>> the messages of `message` events */
    public function messages(): array
    {
        $out = [];
        foreach ($this->chat as $e) {
            if ($e['type'] === 'message' && is_array($e['message'])) {
                /** @var array<string, mixed> $m */
                $m = $e['message'];
                $out[] = $m;
            }
        }

        return $out;
    }

    /** Drives the gateways until `$done()` holds; fails after `$seconds`. */
    public function until(Closure $done, float $seconds = 5.0): void
    {
        $deadline = microtime(true) + $seconds;
        while (! $done()) {
            if (microtime(true) > $deadline) {
                Assert::fail('timed out waiting');
            }
            $this->pump(0.01);
        }
    }

    public function pump(float $wait = 0.0): void
    {
        foreach ($this->gateways as $g) {
            $g->tick($wait / max(1, count($this->gateways)));
        }
        foreach (self::$all as $c) {
            $c->receive();
        }
        $this->receive();
    }

    private function receive(): void
    {
        if ($this->closed) {
            return;
        }
        while (true) {
            $data = @fread($this->socket, 65_536);
            if ($data === false || $data === '') {
                if (feof($this->socket)) {
                    $this->closed = true;
                }
                break;
            }
            $this->in .= $data;
        }
        $this->parse();
    }

    private function parse(): void
    {
        $end = strpos($this->in, "\r\n\r\n");
        if ($end === false || ! str_starts_with($this->in, 'HTTP/1.1 101')) {
            return;
        }
        $buffer = substr($this->in, $end + 4);
        $offset = 0;
        while (strlen($buffer) - $offset >= 2) {
            $b1 = ord($buffer[$offset + 1]);
            $length = $b1 & 0x7F;
            $head = 2;
            if ($length === 126) {
                $length = (int) unpack('n', substr($buffer, $offset + 2, 2))[1];
                $head = 4;
            } elseif ($length === 127) {
                $length = (int) unpack('J', substr($buffer, $offset + 2, 8))[1];
                $head = 10;
            }
            if (strlen($buffer) - $offset < $head + $length) {
                break;
            }
            $opcode = ord($buffer[$offset]) & 0x0F;
            $payload = substr($buffer, $offset + $head, $length);
            $offset += $head + $length;
            if ($opcode === WebSocket::TEXT || $opcode === WebSocket::BINARY) {
                $this->stomp .= $payload;
            } elseif ($opcode === WebSocket::CLOSE) {
                $this->closed = true;
            }
        }
        $this->in = substr($this->in, 0, $end + 4).substr($buffer, $offset);
        while (($f = Frame::parse($this->stomp)) !== null) {
            if ($f->command === '') {
                continue;
            }
            $this->frames[] = $f;
            if ($f->command === 'MESSAGE') {
                $property = $this->subscriptions[$f->header('subscription') ?? ''] ?? null;
                $body = json_decode($f->body, true);
                if ($property !== null && is_array($body)) {
                    $this->{$property}[] = $body;
                }
            }
        }
    }

    private function write(string $bytes): void
    {
        stream_set_blocking($this->socket, true);
        fwrite($this->socket, $bytes);
        stream_set_blocking($this->socket, false);
    }
}
