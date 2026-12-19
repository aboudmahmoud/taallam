<?php

declare(strict_types=1);

namespace App\Platform\Search;

/**
 * A module's part of the global search (M35, Kotlin `SearchProvider`), tagged {@see self::TAG}. The module that owns the
 * records answers for them: it checks the caller's permission and data scope itself and returns nothing when the caller
 * may not see them. Text matches as PostgreSQL's `search_vector @@ search_query` did: every typed word starts a word of
 * the record ({@see SearchMatch}).
 */
interface SearchProvider
{
    public const string TAG = 'search.providers';

    /** @return list<string> */
    public function types(): array;

    /** @return list<SearchHit> */
    public function search(string $type, string $q, int $limit): array;
}
