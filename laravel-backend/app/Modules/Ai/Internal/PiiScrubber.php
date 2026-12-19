<?php

declare(strict_types=1);

namespace App\Modules\Ai\Internal;

/** Last line of defence: removes what identifies a person from text that leaves the server (Kotlin `PiiScrubber`). */
final class PiiScrubber
{
    private const string D = '[0-9\x{0660}-\x{0669}]';

    public static function clean(string $text): string
    {
        $d = self::D;
        $email = '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/u';
        $nationalId = "/(?<!{$d})[23\x{0662}\x{0663}]{$d}{13}(?!{$d})/u";
        $phone = "/(?<!{$d})(?:(?:\\+|00){$d}{1,3}[ -]?{$d}(?:[ -]?{$d}){7,11}|[0\x{0660}][1\x{0661}][0125\x{0660}\x{0661}\x{0662}\x{0665}](?:[ -]?{$d}){8})(?!{$d})/u";

        return (string) preg_replace([$email, $nationalId, $phone], '[removed]', $text);
    }
}
