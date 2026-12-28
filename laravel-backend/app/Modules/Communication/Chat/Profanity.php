<?php

declare(strict_types=1);

namespace App\Modules\Communication\Chat;

/**
 * Profanity filter (R24.3, Kotlin `Profanity`). Text and terms are compared after the same Arabic normalization as search
 * (tashkeel and tatweel removed, alef forms, ى and ة unified, lower case) and on whole words, so "الغبي" with or without
 * tashkeel is caught while ordinary words containing the letters are not. Repeated letters ("غبيييي") are collapsed.
 */
final class Profanity
{
    /** A small built-in list in both languages; schools extend it in the chat policy. */
    public const array BUILT_IN = ['غبي', 'حمار', 'حيوان', 'تافه', 'كلب', 'حقير', 'stupid', 'idiot', 'dumb', 'loser', 'shut up'];

    private const string TASHKEEL = '/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u';

    private const string REPEATS = '/(\p{L})\1{2,}/u';

    private const string WORD = '/[\p{L}\p{N}]+/u';

    private const array LETTERS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه'];

    public static function normalize(string $s): string
    {
        $folded = strtr((string) preg_replace(self::TASHKEEL, '', mb_strtolower($s, 'UTF-8')), self::LETTERS);

        return (string) preg_replace(self::REPEATS, '$1', $folded);
    }

    /**
     * Terms found in $text (normalized forms), from the built-in list and the school's $extra terms.
     *
     * @param  list<string>  $extra
     * @return list<string>
     */
    public static function find(string $text, array $extra): array
    {
        preg_match_all(self::WORD, self::normalize($text), $m);
        $words = $m[0];
        $joined = ' '.implode(' ', $words).' ';

        return array_values(array_filter(self::terms($extra), static function (string $term) use ($words, $joined): bool {
            if (str_contains($term, ' ')) {
                return str_contains($joined, " {$term} ");
            }
            foreach ($words as $w) {
                if (self::hits($w, $term)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Replaces every word that carries a listed term with asterisks of the same length.
     *
     * @param  list<string>  $extra
     */
    public static function mask(string $text, array $extra): string
    {
        $single = array_values(array_filter(self::terms($extra), static fn (string $t): bool => ! str_contains($t, ' ')));

        return (string) preg_replace_callback(self::WORD, static function (array $m) use ($single): string {
            $w = self::normalize($m[0]);
            foreach ($single as $t) {
                if (self::hits($w, $t)) {
                    return str_repeat('*', mb_strlen($m[0], 'UTF-8'));
                }
            }

            return $m[0];
        }, $text);
    }

    /**
     * @param  list<string>  $extra
     * @return list<string>
     */
    private static function terms(array $extra): array
    {
        $out = [];
        foreach ([...self::BUILT_IN, ...$extra] as $t) {
            $n = trim(self::normalize($t));
            if ($n !== '') {
                $out[$n] = true;
            }
        }

        return array_map(strval(...), array_keys($out));
    }

    /**
     * Whether $word is $term itself or $term with the article and the attached particles Arabic writes before a word
     * (و، ف، ب، ل; ل + ال is written لل): "الغبي", "والغبي", "للغبي" all carry "غبي"; "غبية" does not.
     */
    private static function hits(string $word, string $term): bool
    {
        if ($word === $term || $word === 'ال'.$term) {
            return true;
        }
        if (str_starts_with($word, 'لل') && mb_substr($word, 2, null, 'UTF-8') === $term) {
            return true;
        }
        if (mb_strlen($word, 'UTF-8') > mb_strlen($term, 'UTF-8') && in_array(mb_substr($word, 0, 1, 'UTF-8'), ['و', 'ف', 'ب', 'ل'], true)) {
            $rest = mb_substr($word, 1, null, 'UTF-8');

            return $rest === $term || $rest === 'ال'.$term;
        }

        return false;
    }
}
