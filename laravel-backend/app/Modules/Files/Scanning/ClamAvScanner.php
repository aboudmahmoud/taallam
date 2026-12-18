<?php

declare(strict_types=1);

namespace App\Modules\Files\Scanning;

use RuntimeException;

/**
 * clamd over TCP with the INSTREAM protocol (Kotlin `ClamAvScanner`): "zINSTREAM\0", then
 * chunks prefixed with a 4-byte big-endian length, then a zero length; the reply ends in
 * "OK" or "<signature> FOUND".
 */
final readonly class ClamAvScanner implements MalwareScanner
{
    public function __construct(private string $host, private int $port, private int $timeoutSeconds = 30) {}

    public function scan($content): ScanResult
    {
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errno, $error, $this->timeoutSeconds);
        if ($socket === false) {
            throw new RuntimeException("clamd is not reachable: {$error}");
        }
        try {
            stream_set_timeout($socket, $this->timeoutSeconds);
            fwrite($socket, "zINSTREAM\0");
            while (! feof($content)) {
                $chunk = fread($content, 32 * 1024);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                fwrite($socket, pack('N', strlen($chunk)).$chunk);
            }
            fwrite($socket, pack('N', 0));
            $reply = rtrim((string) stream_get_contents($socket), "\0\n");
        } finally {
            fclose($socket);
        }

        return self::parse($reply);
    }

    public static function parse(string $reply): ScanResult
    {
        if (str_ends_with($reply, 'OK')) {
            return ScanResult::clean();
        }
        if (str_ends_with($reply, 'FOUND')) {
            $after = str_contains($reply, ': ') ? substr($reply, strpos($reply, ': ') + 2) : $reply;

            return ScanResult::infected(str_ends_with($after, ' FOUND') ? substr($after, 0, -6) : $after);
        }
        throw new RuntimeException("Unexpected clamd reply: {$reply}");
    }
}
