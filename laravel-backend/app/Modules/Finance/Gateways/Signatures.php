<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

use Brick\Math\BigDecimal;

/** Signature helpers of the gateway adapters (Kotlin `Signatures`). */
final class Signatures
{
    public static function hmacHex(string $algorithm, string $secret, string $data): string
    {
        return hash_hmac($algorithm, $data, $secret);
    }

    public static function sha256Hex(string $data): string
    {
        return hash('sha256', $data);
    }

    /** Constant-time comparison of hex digests (case-insensitive). */
    public static function equalHex(string $a, string $b): bool
    {
        return hash_equals(strtolower($a), strtolower($b));
    }

    public static function major(int $minor): string
    {
        return (string) BigDecimal::ofUnscaledValue($minor, 2);
    }

    /**
     * Decodes a JSON document keeping numbers as their text (Jackson's `asString()` of a number node), so signatures
     * over notification fields see exactly what the gateway sent. Null for anything that is not a JSON object.
     *
     * @return array<string, mixed>|null
     */
    public static function decode(string $body): ?array
    {
        $value = json_decode($body, true, 64, JSON_BIGINT_AS_STRING);
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }

        return $value;
    }

    /** Text of a scalar JSON value as Jackson writes it: booleans as true/false, numbers as written. */
    public static function text(mixed $value): string
    {
        return match (true) {
            $value === null, is_array($value) => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            is_int($value), is_string($value) => (string) $value,
            default => '',
        };
    }

    /** A JSON number (or numeric string) as an exact decimal; null when it is not one. */
    public static function decimal(mixed $value): ?BigDecimal
    {
        if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
            return null;
        }

        return BigDecimal::of(self::text($value));
    }

    /**
     * The value at a dotted path of a decoded document.
     *
     * @param  array<array-key, mixed>  $doc
     */
    public static function at(array $doc, string $path): mixed
    {
        $node = $doc;
        foreach (explode('.', $path) as $part) {
            if (! is_array($node) || ! array_key_exists($part, $node)) {
                return null;
            }
            $node = $node[$part];
        }

        return $node;
    }
}
