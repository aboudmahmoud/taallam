<?php

declare(strict_types=1);

namespace App\Modules\Files\Scanning;

/**
 * Checks that content matches its declared type by magic bytes (Kotlin `ContentSniffer`), so a
 * renamed executable cannot be stored as a PDF. Text types must be UTF-8 without NUL bytes.
 */
final class ContentSniffer
{
    private const string ZIP = "PK\x03\x04";

    private const array SIGNATURES = [
        'application/pdf' => ['%PDF-'],
        'image/png' => ["\x89PNG"],
        'image/jpeg' => ["\xFF\xD8\xFF"],
        'image/webp' => ['RIFF'],
        'image/gif' => ['GIF8'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => [self::ZIP],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => [self::ZIP],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => [self::ZIP],
        'application/zip' => [self::ZIP],
        'audio/mpeg' => ['ID3', "\xFF\xFB"],
        'audio/mp4' => [],
        'video/mp4' => [],
    ];

    private const array TEXT_TYPES = ['text/csv', 'text/plain', 'application/json'];

    /** @return list<string> every accepted type, in the Kotlin order */
    public static function allowed(): array
    {
        return [...array_keys(self::SIGNATURES), ...self::TEXT_TYPES];
    }

    /** Null when `$head` (the first bytes) is consistent with `$mime`, otherwise a reason. */
    public static function check(string $mime, string $head): ?string
    {
        if (in_array($mime, self::TEXT_TYPES, true)) {
            if (str_contains($head, "\0")) {
                return 'binary content declared as text';
            }
            // The head may cut a multi-byte character; ignore up to 3 trailing bytes.
            foreach ([0, 1, 2, 3] as $cut) {
                if (strlen($head) >= $cut && mb_check_encoding(substr($head, 0, strlen($head) - $cut), 'UTF-8')) {
                    return null;
                }
            }

            return 'text is not UTF-8';
        }
        if (! array_key_exists($mime, self::SIGNATURES)) {
            return "type {$mime} is not accepted";
        }
        if ($mime === 'audio/mp4' || $mime === 'video/mp4') {
            return strlen($head) >= 8 && substr($head, 4, 4) === 'ftyp' ? null : 'content is not MP4';
        }
        foreach (self::SIGNATURES[$mime] as $signature) {
            if (str_starts_with($head, $signature)) {
                return null;
            }
        }

        return "content does not match {$mime}";
    }
}
