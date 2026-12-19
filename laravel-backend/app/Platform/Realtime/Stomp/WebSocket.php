<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Stomp;

/**
 * The server side of RFC 6455, as much as STOMP needs: the opening handshake, masked client frames (text, binary,
 * continuation, ping, pong, close) and unmasked server frames.
 */
final class WebSocket
{
    public const int TEXT = 0x1;

    public const int BINARY = 0x2;

    public const int CLOSE = 0x8;

    public const int PING = 0x9;

    public const int PONG = 0xA;

    private const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    private const int MAX_REQUEST = 8192;

    /**
     * Reads the opening handshake off the front of `$buffer`: null while it is incomplete, otherwise the response to send
     * and whether the connection is now open (a refusal closes it after the response).
     *
     * @param  list<string>  $origins  allowed Origin patterns (`*` matches anything); a request without Origin (a native app) is allowed
     * @return array{response: string, open: bool}|null
     */
    public static function handshake(string &$buffer, string $path, array $origins): ?array
    {
        $end = strpos($buffer, "\r\n\r\n");
        if ($end === false) {
            return strlen($buffer) > self::MAX_REQUEST ? ['response' => self::refuse(431, 'Request Header Fields Too Large'), 'open' => false] : null;
        }
        $lines = explode("\r\n", substr($buffer, 0, $end));
        $buffer = substr($buffer, $end + 4);
        if (preg_match('#^GET (\S+) HTTP/1\.1$#', array_shift($lines), $m) !== 1) {
            return ['response' => self::refuse(400, 'Bad Request'), 'open' => false];
        }
        $target = (string) parse_url($m[1], PHP_URL_PATH);
        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }
        if (rtrim($target, '/') !== $path) {
            return ['response' => self::refuse(404, 'Not Found'), 'open' => false];
        }
        $key = $headers['sec-websocket-key'] ?? '';
        if (stripos($headers['upgrade'] ?? '', 'websocket') === false || stripos($headers['connection'] ?? '', 'upgrade') === false
            || ($headers['sec-websocket-version'] ?? '') !== '13' || strlen((string) base64_decode($key, true)) !== 16) {
            return ['response' => self::refuse(400, 'Bad Request'), 'open' => false];
        }
        $origin = $headers['origin'] ?? null;
        if ($origin !== null && ! self::allowed($origin, $origins)) {
            return ['response' => self::refuse(403, 'Forbidden'), 'open' => false];
        }
        $offered = array_map(trim(...), explode(',', $headers['sec-websocket-protocol'] ?? ''));
        $protocol = array_values(array_intersect(['v12.stomp', 'v11.stomp', 'v10.stomp'], $offered))[0] ?? null;

        return ['response' => "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            .'Sec-WebSocket-Accept: '.base64_encode(sha1($key.self::GUID, true))."\r\n"
            .($protocol === null ? '' : "Sec-WebSocket-Protocol: {$protocol}\r\n")."\r\n", 'open' => true];
    }

    /**
     * Takes the next complete frame off the front of `$buffer`; null while it is incomplete.
     *
     * @return array{fin: bool, opcode: int, payload: string}|null
     *
     * @throws FrameException for an unmasked or oversized frame
     */
    public static function decode(string &$buffer, int $max): ?array
    {
        if (strlen($buffer) < 2) {
            return null;
        }
        $b0 = ord($buffer[0]);
        $b1 = ord($buffer[1]);
        if (($b1 & 0x80) === 0) {
            throw new FrameException('unmasked-frame');
        }
        $length = $b1 & 0x7F;
        $offset = 2;
        if ($length === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }
            $length = (int) (unpack('n', substr($buffer, 2, 2)) ?: [1 => 0])[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buffer) < 10) {
                return null;
            }
            $length = (int) (unpack('J', substr($buffer, 2, 8)) ?: [1 => 0])[1];
            $offset = 10;
        }
        if ($length > $max || $length < 0) {
            throw new FrameException('frame-too-large');
        }
        if (strlen($buffer) < $offset + 4 + $length) {
            return null;
        }
        $mask = substr($buffer, $offset, 4);
        $data = substr($buffer, $offset + 4, $length);
        $buffer = substr($buffer, $offset + 4 + $length);

        return ['fin' => ($b0 & 0x80) !== 0, 'opcode' => $b0 & 0x0F, 'payload' => $data ^ str_repeat($mask, intdiv($length, 4) + 1)];
    }

    public static function encode(string $payload, int $opcode = self::TEXT): string
    {
        $length = strlen($payload);
        $head = chr(0x80 | $opcode);
        if ($length < 126) {
            $head .= chr($length);
        } elseif ($length < 65_536) {
            $head .= chr(126).pack('n', $length);
        } else {
            $head .= chr(127).pack('J', $length);
        }

        return $head.$payload;
    }

    /** A client frame (masked), for tests and tools that talk to the gateway. */
    public static function clientFrame(string $payload, int $opcode = self::TEXT): string
    {
        $mask = random_bytes(4);
        $length = strlen($payload);
        $head = chr(0x80 | $opcode);
        if ($length < 126) {
            $head .= chr(0x80 | $length);
        } elseif ($length < 65_536) {
            $head .= chr(0x80 | 126).pack('n', $length);
        } else {
            $head .= chr(0x80 | 127).pack('J', $length);
        }

        return $head.$mask.($payload ^ str_repeat($mask, intdiv($length, 4) + 1));
    }

    /** @param list<string> $patterns */
    private static function allowed(string $origin, array $patterns): bool
    {
        return array_any($patterns, fn (string $p): bool => $p === '*' || strcasecmp($p, $origin) === 0 || (str_contains($p, '*') && fnmatch(strtolower($p), strtolower($origin))));
    }

    private static function refuse(int $status, string $reason): string
    {
        return "HTTP/1.1 {$status} {$reason}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n";
    }
}
