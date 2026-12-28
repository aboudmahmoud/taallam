<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * `platform.search_vector(text) @@ platform.search_query(q)` (Kotlin `SearchSql`): every word of the query, as
 * {@see ArabicNormalizer::words()} folds it, must start a word of the text. A `search_words` column is matched with
 * `like '% w%'` per word, after its FULLTEXT index narrowed the rows ({@see FullText}); text without such a column is
 * matched in memory with {@see matches()}.
 */
final class SearchMatch
{
    /** @return list<string> */
    public static function words(string $q): array
    {
        return array_values(array_filter(explode(' ', ArabicNormalizer::words($q)), static fn (string $w): bool => $w !== ''));
    }

    public static function matches(string $text, string $q): bool
    {
        $words = self::words($q);
        if ($words === []) {
            return false;
        }
        $haystack = ArabicNormalizer::words($text);

        return array_all($words, fn ($w): bool => str_contains($haystack, ' '.$w));
    }

    /** Adds the match on a `search_words` column (which starts with a space, as {@see ArabicNormalizer::words()} gives it). */
    public static function where(Builder $query, string $column, string $q): Builder
    {
        $words = self::words($q);
        if ($words === []) {
            return $query->whereRaw('false');
        }
        FullText::narrow($query, $column, $words, true);
        foreach ($words as $w) {
            $query->where($column, 'like', '% '.addcslashes($w, '%_\\').'%');
        }

        return $query;
    }

    /** `platform.search_text(a) = platform.search_text(b)`. */
    public static function same(string $a, string $b): bool
    {
        return ArabicNormalizer::text($a) === ArabicNormalizer::text($b);
    }

    /** `platform.search_text(text) like platform.search_text(q) || '%'`. */
    public static function startsWith(string $text, string $q): bool
    {
        return str_starts_with(ArabicNormalizer::text($text), ArabicNormalizer::text($q));
    }

    /** Both names as one text. */
    public static function name(mixed $name): string
    {
        return is_array($name) ? trim((($name['ar'] ?? '')).' '.(($name['en'] ?? ''))) : (string) $name;
    }
}
