<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Stomp;

/**
 * One STOMP 1.2 frame (https://stomp.github.io/stomp-specification-1.2.html): command, headers (the first of a
 * repeated header wins), body. {@see self::parse()} reads frames off a byte stream and skips the heart-beat EOLs
 * between them.
 */
final readonly class Frame
{
    public const int MAX_BYTES = 65_536;

    /** @param array<string, string> $headers */
    public function __construct(public string $command, public array $headers = [], public string $body = '') {}

    public function header(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }

    /**
     * Takes the next complete frame off the front of `$buffer`; null while it is incomplete. A heart-beat (a lone EOL)
     * comes back as a frame with an empty command.
     *
     * @throws FrameException when the bytes are not STOMP or exceed {@see self::MAX_BYTES}
     */
    public static function parse(string &$buffer): ?self
    {
        if ($buffer === '') {
            return null;
        }
        if ($buffer[0] === "\n" || str_starts_with($buffer, "\r\n")) {
            $buffer = substr($buffer, $buffer[0] === "\n" ? 1 : 2);

            return new self('');
        }
        $end = strpos($buffer, "\n\n");
        $crlf = strpos($buffer, "\r\n\r\n");
        if ($crlf !== false && ($end === false || $crlf < $end)) {
            $headEnd = $crlf;
            $bodyStart = $crlf + 4;
        } elseif ($end !== false) {
            $headEnd = $end;
            $bodyStart = $end + 2;
        } else {
            if (strlen($buffer) > self::MAX_BYTES) {
                throw new FrameException('frame-too-large');
            }

            return null;
        }
        $lines = preg_split('/\r?\n/', substr($buffer, 0, $headEnd)) ?: [];
        $command = (string) array_shift($lines);
        if (preg_match('/^[A-Z]+$/', $command) !== 1) {
            throw new FrameException('malformed-frame');
        }
        $raw = ! in_array($command, ['CONNECT', 'CONNECTED'], true);
        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                throw new FrameException('malformed-frame');
            }
            $name = substr($line, 0, $colon);
            $value = substr($line, $colon + 1);
            if ($raw) {
                $name = self::unescape($name);
                $value = self::unescape($value);
            }
            $headers[$name] ??= $value;
        }
        $length = $headers['content-length'] ?? null;
        if ($length !== null) {
            if (preg_match('/^\d+$/', $length) !== 1 || (int) $length > self::MAX_BYTES) {
                throw new FrameException('malformed-frame');
            }
            if (strlen($buffer) < $bodyStart + (int) $length + 1) {
                return null;
            }
            if ($buffer[$bodyStart + (int) $length] !== "\0") {
                throw new FrameException('malformed-frame');
            }
            $body = substr($buffer, $bodyStart, (int) $length);
            $next = $bodyStart + (int) $length + 1;
        } else {
            $nul = strpos($buffer, "\0", $bodyStart);
            if ($nul === false) {
                if (strlen($buffer) > self::MAX_BYTES) {
                    throw new FrameException('frame-too-large');
                }

                return null;
            }
            $body = substr($buffer, $bodyStart, $nul - $bodyStart);
            $next = $nul + 1;
        }
        $buffer = substr($buffer, $next);

        return new self($command, $headers, $body);
    }

    public function encode(): string
    {
        $raw = ! in_array($this->command, ['CONNECT', 'CONNECTED'], true);
        $out = $this->command."\n";
        $headers = $this->headers;
        if ($this->body !== '' && ! isset($headers['content-length'])) {
            $headers['content-length'] = (string) strlen($this->body);
        }
        foreach ($headers as $name => $value) {
            $out .= ($raw ? self::escape((string) $name) : $name).':'.($raw ? self::escape($value) : $value)."\n";
        }

        return $out."\n".$this->body."\0";
    }

    private static function escape(string $s): string
    {
        return strtr($s, ['\\' => '\\\\', "\r" => '\\r', "\n" => '\\n', ':' => '\\c']);
    }

    private static function unescape(string $s): string
    {
        return (string) preg_replace_callback('/\\\\(.?)/s', static fn (array $m): string => match ($m[1]) {
            '\\' => '\\', 'r' => "\r", 'n' => "\n", 'c' => ':',
            default => throw new FrameException('malformed-frame'),
        }, $s);
    }
}
