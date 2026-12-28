<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Online;

use Normalizer;

/**
 * Text comparison for typed answers (Kotlin `AnswerText`, R14.3): case, Arabic diacritics and tatweel are ignored, the
 * alef, ya, ta marbuta and hamza-carrier variants are folded, Arabic-Indic digits become ASCII, and spacing and leading or
 * trailing punctuation do not matter. "أَحْمَد" matches "احمد"; "مدرسة" matches "مدرسه". NFKC is applied when the intl
 * extension is present.
 */
final class AnswerText
{
    private const array FOLD = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    public static function normalize(string $s): string
    {
        if (class_exists(Normalizer::class)) {
            $s = (string) Normalizer::normalize($s, Normalizer::FORM_KC);
        }
        $t = mb_strtolower($s);
        $t = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{06D6}-\x{06ED}]/u', '', $t);
        $t = strtr($t, self::FOLD);
        $t = (string) preg_replace('/\s+/u', ' ', $t);
        $t = (string) preg_replace('/[\s.,،;؛:!?؟"\'«»()\[\]-]+$/u', '', $t);

        return trim((string) preg_replace('/^[\s"\'«»(\[-]+/u', '', $t));
    }

    /** @param array<array-key, mixed> $accepted */
    public static function matchesAny(?string $answer, array $accepted): bool
    {
        $a = $answer === null ? '' : self::normalize($answer);
        if ($a === '') {
            return false;
        }

        return array_any($accepted, fn ($x): bool => is_string($x) && self::normalize($x) === $a);
    }
}
