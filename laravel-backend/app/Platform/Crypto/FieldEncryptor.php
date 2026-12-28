<?php

declare(strict_types=1);

namespace App\Platform\Crypto;

use Closure;
use InvalidArgumentException;

/**
 * AES-256-GCM for sensitive columns (national ids, medical notes, TOTP secrets), byte-compatible
 * with the Kotlin `FieldEncryptor` (04 §8): `base64(0x01 | IV (12 bytes) | ciphertext | tag (16))`.
 * Values written by either side decrypt on the other; the ETL copies ciphertexts verbatim.
 *
 * The key (32 bytes, base64) comes from `taallam.security.field_key`, never from the repository.
 * {@see derivedKey()} gives per-purpose keys (HMAC-SHA256(key, label)), e.g. `files`,
 * `file-links`, `national-id`; {@see keyedHash()} is the keyed lookup hash used next to
 * encrypted values (hex HMAC-SHA256 under a derived key).
 */
final readonly class FieldEncryptor
{
    public const int VERSION = 1;

    private const string CIPHER = 'aes-256-gcm';

    private string $key;

    /** @var Closure(int<1, max>): string */
    private Closure $random;

    /** @param (Closure(int<1, max>): string)|null $random source of IVs (tests only) */
    public function __construct(string $base64Key, ?Closure $random = null)
    {
        $key = base64_decode($base64Key, true);
        if ($key === false || strlen($key) !== 32) {
            throw new InvalidArgumentException('Field key must be 32 bytes');
        }
        $this->key = $key;
        $this->random = $random ?? random_bytes(...);
    }

    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    public function encrypt(?string $plain): ?string
    {
        if ($plain === null) {
            return null;
        }
        $iv = ($this->random)(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false || strlen($iv) !== 12) {
            throw new InvalidCiphertext('Encryption failed');
        }

        return base64_encode(chr(self::VERSION).$iv.$ciphertext.$tag);
    }

    public function decrypt(?string $encoded): ?string
    {
        if ($encoded === null) {
            return null;
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || $bytes === '') {
            throw new InvalidCiphertext('Ciphertext is not base64');
        }
        if (ord($bytes[0]) !== self::VERSION) {
            throw new InvalidCiphertext('Unknown ciphertext version');
        }
        if (strlen($bytes) < 1 + 12 + 16) {
            throw new InvalidCiphertext('Truncated ciphertext');
        }

        $plain = openssl_decrypt(substr($bytes, 13, -16), self::CIPHER, $this->key, OPENSSL_RAW_DATA, substr($bytes, 1, 12), substr($bytes, -16));
        if ($plain === false) {
            throw new InvalidCiphertext('Ciphertext does not authenticate');
        }

        return $plain;
    }

    /** 32 bytes derived from this key for `$label` (HMAC-SHA256), for signing links, hashes, files. */
    public function derivedKey(string $label): string
    {
        return hash_hmac('sha256', $label, $this->key, true);
    }

    /** Hex HMAC-SHA256 of `$value` under the key derived for `$label` (e.g. `national-id`). */
    public function keyedHash(string $label, string $value): string
    {
        return hash_hmac('sha256', $value, $this->derivedKey($label));
    }
}
