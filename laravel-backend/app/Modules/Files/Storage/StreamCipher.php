<?php

declare(strict_types=1);

namespace App\Modules\Files\Storage;

use RuntimeException;
use SensitiveParameter;

/**
 * Encryption of stored file content (03 §4.7, 04 §8).
 *
 *  - v1 (written by Kotlin `StreamEncryptor`): `0x01 | IV(12) | AES-256-GCM ciphertext | tag(16)`
 *    over the whole content. PHP's GCM is not streaming, so v1 is decrypted in memory
 *    (files are at most 100 MiB). It is read, never written.
 *  - v2 (written here): `0x02 | secretstream header(24) | chunks`, each chunk a 4-byte
 *    big-endian length and a libsodium secretstream XChaCha20-Poly1305 message of up to
 *    1 MiB of content; the last one carries the FINAL tag, so a truncated file fails.
 *
 * Both use the 32-byte key derived from the field key for "files".
 */
final readonly class StreamCipher
{
    public const int CHUNK = 1024 * 1024;

    public function __construct(#[SensitiveParameter] private string $key) {}

    /**
     * Encrypts everything read from `$in` to `$out` (v2). Calls `$onPlain` with each plain chunk
     * (for size limits and checksums); it may throw to stop.
     *
     * @param  resource  $in
     * @param  resource  $out
     * @param  callable(string): void  $onPlain
     */
    public function encrypt($in, $out, callable $onPlain): void
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key);
        self::write($out, "\x02".$header);
        $chunk = self::readFull($in, self::CHUNK);
        while (true) {
            $next = $chunk === '' ? '' : self::readFull($in, self::CHUNK);
            $onPlain($chunk);
            $last = $next === '';
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push(
                $state, $chunk, '', $last ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE,
            );
            self::write($out, pack('N', strlen($cipher)).$cipher);
            if ($last) {
                return;
            }
            $chunk = $next;
        }
    }

    /**
     * Decrypts a stored blob (v1 or v2) from `$in`, writing the content to `$out`.
     *
     * @param  resource  $in
     * @param  resource  $out
     */
    public function decrypt($in, $out): void
    {
        $version = fread($in, 1);
        match ($version) {
            "\x01" => $this->decryptV1($in, $out),
            "\x02" => $this->decryptV2($in, $out),
            default => throw new RuntimeException('Unknown ciphertext version'),
        };
    }

    /**
     * @param  resource  $in
     * @param  resource  $out
     */
    private function decryptV1($in, $out): void
    {
        $iv = self::readFull($in, 12);
        if (strlen($iv) !== 12) {
            throw new RuntimeException('Truncated ciphertext');
        }
        $rest = stream_get_contents($in);
        if ($rest === false || strlen($rest) < 16) {
            throw new RuntimeException('Truncated ciphertext');
        }
        $plain = openssl_decrypt(substr($rest, 0, -16), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, substr($rest, -16));
        if ($plain === false) {
            throw new RuntimeException('File content failed authentication');
        }
        self::write($out, $plain);
    }

    /**
     * @param  resource  $in
     * @param  resource  $out
     */
    private function decryptV2($in, $out): void
    {
        $header = self::readFull($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            throw new RuntimeException('Truncated ciphertext');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->key);
        while (true) {
            $length = self::readFull($in, 4);
            if (strlen($length) !== 4) {
                throw new RuntimeException('Truncated ciphertext');
            }
            /** @var array{1: int} $n */
            $n = unpack('N', $length);
            $cipher = self::readFull($in, $n[1]);
            $result = strlen($cipher) === $n[1] ? sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher) : false;
            if ($result === false) {
                throw new RuntimeException('File content failed authentication');
            }
            [$plain, $tag] = $result;
            self::write($out, $plain);
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                return;
            }
        }
    }

    /**
     * v1 encryption, for tests and migration checks only: what Kotlin writes.
     */
    public function encryptV1(string $plain, string $iv): string
    {
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);

        return "\x01".$iv.$cipher.$tag;
    }

    /** @param resource $in */
    private static function readFull($in, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && ! feof($in)) {
            $part = fread($in, max(1, $length - strlen($data)));
            if ($part === false || $part === '') {
                break;
            }
            $data .= $part;
        }

        return $data;
    }

    /** @param resource $out */
    private static function write($out, string $data): void
    {
        if ($data !== '' && fwrite($out, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write file content');
        }
    }
}
