<?php

declare(strict_types=1);

namespace App\Platform\Search;

/**
 * The Arabic search normalisation of the PostgreSQL functions, reproduced exactly (04 §4.7):
 *
 *  - {@see text()}  = `platform.search_text`: lower case, no tashkeel or tatweel, one form of
 *    alef, ya and ta marbuta, hamza carriers unified, punctuation as spaces, trimmed;
 *  - {@see words()} = `platform.search_words`: the same without the article `ال` at the start
 *    of each word, so that رياض finds الرياضيات (with the leading space PostgreSQL keeps);
 *  - {@see communication()} = `communication.normalize` (chat message search);
 *  - {@see prefixQuery()}: `platform.search_query` (`w1:* & w2:*`) as a MySQL boolean-mode
 *    query `+w1* +w2*` for `MATCH(search_words) AGAINST (… IN BOOLEAN MODE)`.
 *
 * As in PostgreSQL, the removed range U+064B–U+0670 also contains the Arabic-Indic digits
 * U+0660–U+0669: they are deleted, not turned into 0–9 (unlike Kotlin `SearchText`, which
 * compares in memory). Stored columns and queries both use this class, so they agree.
 */
final class ArabicNormalizer
{
    private const string MARKS = '/[\x{064B}-\x{0670}\x{0640}]/u';

    private const string SEPARATORS = '/[-_\/\\\\.,:;()+#"\'{}<>|&!*@%=?،؛؟\[\]\t\n\x0B\f\r ]+/u';

    private const array SEARCH_MAP = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    private const array COMMUNICATION_MAP = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
    ];

    public static function text(?string $text): string
    {
        $folded = strtr(self::stripMarks($text), self::SEARCH_MAP);

        return trim((string) preg_replace(self::SEPARATORS, ' ', $folded), ' ');
    }

    public static function words(?string $text): string
    {
        return (string) preg_replace('/ ال(?=[^ ])/u', ' ', ' '.self::text($text));
    }

    public static function communication(?string $text): string
    {
        return strtr(self::stripMarks($text), self::COMMUNICATION_MAP);
    }

    /** `+w1* +w2*`: every typed word must start a word of the text; null when nothing searchable was typed. */
    public static function prefixQuery(?string $query): ?string
    {
        $terms = [];
        foreach (explode(' ', self::words($query)) as $word) {
            $word = str_replace('~', '', $word); // the one boolean operator the separators keep
            if ($word !== '') {
                $terms[] = '+'.$word.'*';
            }
        }

        return $terms === [] ? null : implode(' ', $terms);
    }

    /**
     * `plainto_tsquery('simple', communication.normalize(q))` for message search: every word
     * of the query, whole (`+w1 +w2`), words split on anything but letters and digits.
     */
    public static function wordsQuery(?string $query): ?string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', self::communication($query), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return null;
        }

        return implode(' ', array_map(static fn (string $w): string => '+'.$w, $words));
    }

    private static function stripMarks(?string $text): string
    {
        return (string) preg_replace(self::MARKS, '', mb_strtolower($text ?? '', 'UTF-8'));
    }
}
