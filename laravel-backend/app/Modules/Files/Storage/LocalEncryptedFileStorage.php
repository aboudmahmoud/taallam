<?php

declare(strict_types=1);

namespace App\Modules\Files\Storage;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;

/**
 * Local-disk storage encrypted at rest (Kotlin `LocalEncryptedFileStorage`), in the same
 * directory layout, so the Kotlin data directory can be used as it is. Writes go to a temporary
 * file and are moved into place, so a failed upload never leaves a partial object behind.
 */
final readonly class LocalEncryptedFileStorage implements FileStorage
{
    public function __construct(private string $root, private StreamCipher $cipher)
    {
        if (! is_dir($root) && ! @mkdir($root, 0o700, true) && ! is_dir($root)) {
            throw new RuntimeException("Cannot create the file store {$root}");
        }
    }

    public function put(string $key, $content, int $maxBytes, callable $onPlain): int
    {
        $target = $this->resolve($key);
        $dir = dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0o700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create the file directory');
        }
        $tmp = tempnam($dir, '.upload');
        if ($tmp === false) {
            throw new RuntimeException('Cannot create a temporary file');
        }
        try {
            $out = fopen($tmp, 'wb');
            if ($out === false) {
                throw new RuntimeException('Cannot write the temporary file');
            }
            $total = 0;
            try {
                $this->cipher->encrypt($content, $out, static function (string $plain) use (&$total, $maxBytes, $onPlain): void {
                    $total += strlen($plain);
                    if ($total > $maxBytes) {
                        throw new TooLarge;
                    }
                    $onPlain($plain);
                });
            } finally {
                fclose($out);
            }
            if (! rename($tmp, $target)) {
                throw new RuntimeException('Cannot move the file into place');
            }

            return $total;
        } finally {
            if (is_file($tmp)) {
                File::delete($tmp);
            }
        }
    }

    public function get(string $key)
    {
        $in = fopen($this->resolve($key), 'rb');
        if ($in === false) {
            throw new RuntimeException('Stored file is missing');
        }
        $out = fopen('php://temp/maxmemory:'.(8 * 1024 * 1024), 'w+b');
        if ($out === false) {
            throw new RuntimeException('Cannot open a buffer');
        }
        try {
            $this->cipher->decrypt($in, $out);
        } finally {
            fclose($in);
        }
        rewind($out);

        return $out;
    }

    public function delete(string $key): void
    {
        $path = $this->resolve($key);
        if (is_file($path)) {
            File::delete($path);
        }
    }

    private function resolve(string $key): string
    {
        if (preg_match('#^[a-z0-9/_-]+$#', $key) !== 1 || str_contains($key, '..')) {
            throw new InvalidArgumentException('Invalid storage key');
        }

        return rtrim($this->root, '/').'/'.$key;
    }
}
