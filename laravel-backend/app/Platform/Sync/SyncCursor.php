<?php

declare(strict_types=1);

namespace App\Platform\Sync;

use App\Platform\Http\Problems\DomainProblem;

/** Cursor helper: an opaque, URL-safe wrapper around a change sequence number (`s:<seq>`, base64url without padding). */
final class SyncCursor
{
    public static function encode(int $seq): string
    {
        return self::b64("s:{$seq}");
    }

    public static function decode(?string $cursor): int
    {
        if ($cursor === null || trim($cursor) === '') {
            return 0;
        }
        $text = self::unb64($cursor);
        if ($text === null || ! str_starts_with($text, 's:') || preg_match('/^-?\d{1,19}$/', substr($text, 2)) !== 1) {
            throw new DomainProblem('invalid-cursor', 'The sync cursor is not valid');
        }

        return (int) substr($text, 2);
    }

    public static function b64(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    /** Java's URL decoder: the URL-safe alphabet only, padding optional. */
    public static function unb64(string $cursor): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*={0,2}$/', $cursor) !== 1 || strlen(rtrim($cursor, '=')) % 4 === 1) {
            return null;
        }
        $text = base64_decode(strtr(rtrim($cursor, '='), '-_', '+/'), true);

        return $text === false || ! mb_check_encoding($text, 'UTF-8') ? null : $text;
    }
}
