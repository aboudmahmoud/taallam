<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The FULLTEXT index of a `search_words` column as a fast first filter (P13-T05). The word-bounded `like` that follows
 * stays the definition of a match, so MATCH may only narrow: it gets the words the index certainly holds (letters and
 * digits, at least innodb_ft_min_token_size long) and is left out when there are none.
 *
 * InnoDB shows FULLTEXT changes only after commit, so a search inside the transaction that wrote the rows would miss them:
 * taallam.search.fulltext turns the filter off where that matters (the test suite, whose tests run in one transaction).
 */
final class FullText
{
    private static ?int $minToken = null;

    /**
     * @param  list<string>  $words  normalised words
     * @param  bool  $prefix  `w*` (a word starting with w) or `w` (the whole word)
     */
    public static function narrow(Builder $query, string $column, array $words, bool $prefix): Builder
    {
        if (! (bool) config('taallam.search.fulltext', true)) {
            return $query;
        }
        $min = self::$minToken ??= max(1, (int) (DB::selectOne('select @@innodb_ft_min_token_size as size')->size ?? 3));
        $terms = [];
        foreach ($words as $w) {
            if (preg_match('/^[\p{L}\p{N}]+$/u', $w) === 1 && mb_strlen($w) >= $min) {
                $terms[] = '+'.$w.($prefix ? '*' : '');
            }
        }

        return $terms === [] ? $query : $query->whereFullText($column, implode(' ', array_unique($terms)), ['mode' => 'boolean']);
    }
}
