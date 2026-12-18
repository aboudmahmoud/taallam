<?php

declare(strict_types=1);

namespace App\Modules\Identity\Tokens;

use InvalidArgumentException;

/** Base64url without padding (RFC 7515 §2), as JOSE and the refresh tokens use it. */
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function decode(string $text): string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? throw new InvalidArgumentException('Invalid base64url text') : $bytes;
    }
}
