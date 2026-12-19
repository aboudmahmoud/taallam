<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Drivers;

use App\Platform\Realtime\RealtimeFeed;
use Illuminate\Support\Facades\Log;

/**
 * One SUBSCRIBE connection to Redis, read without blocking (RESP2 push messages). A lost connection is opened again,
 * at most once a second.
 */
final class RedisRealtimeFeed implements RealtimeFeed
{
    /** @var resource|null */
    private $socket;

    private string $buffer = '';

    private float $retryAt = 0.0;

    /** @param list<string> $channels */
    public function __construct(
        private readonly array $channels,
        private readonly string $host,
        private readonly int $port,
        private readonly ?string $username,
        private readonly ?string $password,
    ) {
        $this->open();
    }

    public function stream(): mixed
    {
        return $this->socket;
    }

    public function poll(): array
    {
        if ($this->socket === null) {
            $this->open();

            return [];
        }
        while (true) {
            $data = @fread($this->socket, 65_536);
            if ($data === false || $data === '') {
                if (! is_resource($this->socket) || feof($this->socket)) {
                    Log::warning('Realtime bus lost its Redis connection; reconnecting');
                    $this->close();
                }
                break;
            }
            $this->buffer .= $data;
        }
        $out = [];
        while (($reply = self::parse($this->buffer)) !== null) {
            if (is_array($reply) && count($reply) === 3 && $reply[0] === 'message' && is_string($reply[1]) && is_string($reply[2])) {
                $payload = json_decode($reply[2], true);
                if (is_array($payload)) {
                    /** @var array<string, mixed> $payload */
                    $out[] = ['channel' => $reply[1], 'payload' => $payload];
                }
            }
        }

        return $out;
    }

    public function close(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->buffer = '';
    }

    private function open(): void
    {
        if (microtime(true) < $this->retryAt) {
            return;
        }
        $this->retryAt = microtime(true) + 1.0;
        $socket = @stream_socket_client("tcp://{$this->host}:{$this->port}", $code, $message, 2.0);
        if ($socket === false) {
            Log::warning("Realtime bus cannot reach Redis at {$this->host}:{$this->port}: {$message}");

            return;
        }
        $commands = '';
        if ($this->password !== null && $this->password !== '') {
            $commands .= self::command($this->username !== null && $this->username !== '' ? ['AUTH', $this->username, $this->password] : ['AUTH', $this->password]);
        }
        $commands .= self::command(['SUBSCRIBE', ...$this->channels]);
        fwrite($socket, $commands);
        stream_set_blocking($socket, false);
        $this->socket = $socket;
    }

    /** @param list<string> $parts */
    public static function command(array $parts): string
    {
        $out = '*'.count($parts)."\r\n";
        foreach ($parts as $p) {
            $out .= '$'.strlen($p)."\r\n{$p}\r\n";
        }

        return $out;
    }

    /**
     * Takes one RESP2 reply off the front of `$buffer`; null while it is incomplete. Errors come back as `['-', text]`.
     *
     * @return array<int, mixed>|string|int|null
     */
    public static function parse(string &$buffer): array|string|int|null
    {
        $offset = 0;
        $reply = self::read($buffer, $offset);
        if ($reply === false) {
            return null;
        }
        $buffer = substr($buffer, $offset);

        return $reply;
    }

    /** @return array<int, mixed>|string|int|null|false false: incomplete */
    private static function read(string $buffer, int &$offset): array|string|int|null|false
    {
        $end = strpos($buffer, "\r\n", $offset);
        if ($end === false) {
            return false;
        }
        $type = $buffer[$offset] ?? '';
        $line = substr($buffer, $offset + 1, $end - $offset - 1);
        $next = $end + 2;
        switch ($type) {
            case '+':
                $offset = $next;

                return $line;
            case '-':
                $offset = $next;
                Log::warning("Redis said: {$line}");

                return ['-', $line];
            case ':':
                $offset = $next;

                return (int) $line;
            case '$':
                $length = (int) $line;
                if ($length < 0) {
                    $offset = $next;

                    return null;
                }
                if (strlen($buffer) < $next + $length + 2) {
                    return false;
                }
                $offset = $next + $length + 2;

                return substr($buffer, $next, $length);
            case '*':
                $count = (int) $line;
                $items = [];
                $at = $next;
                for ($i = 0; $i < $count; $i++) {
                    $item = self::read($buffer, $at);
                    if ($item === false) {
                        return false;
                    }
                    $items[] = $item;
                }
                $offset = $at;

                return $items;
            default:
                $offset = $next;

                return ['-', 'unexpected reply'];
        }
    }
}
