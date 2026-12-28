<?php

declare(strict_types=1);

use App\Platform\Search\ArabicNormalizer;

/**
 * The vector file holds the values of the PostgreSQL functions for each input, computed by a
 * re-implementation of their SQL (tests/Fixtures/search/generate_search_vectors.py; no
 * PostgreSQL was available to generate them from the database itself).
 *
 * @return array<string, array{array{input: ?string, searchText: string, searchWords: string, communication: string, prefixQuery: ?string}}>
 */
function searchVectors(): array
{
    $file = dirname(__DIR__, 2).'/Fixtures/search/arabic-search-vectors.json';
    $cases = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['cases'];
    $named = [];
    foreach ($cases as $i => $case) {
        $named[sprintf('%02d %s', $i, json_encode($case['input'], JSON_UNESCAPED_UNICODE))] = [$case];
    }

    return $named;
}

it('reproduces platform.search_text, search_words, communication.normalize and the prefix query', function (array $case): void {
    expect(ArabicNormalizer::text($case['input']))->toBe($case['searchText'])
        ->and(ArabicNormalizer::words($case['input']))->toBe($case['searchWords'])
        ->and(ArabicNormalizer::communication($case['input']))->toBe($case['communication'])
        ->and(ArabicNormalizer::prefixQuery($case['input']))->toBe($case['prefixQuery']);
})->with(searchVectors());

it('lets either spelling find the other', function (): void {
    $stored = ArabicNormalizer::words('الرياضيات - مُعَلِّمة فاطِمَة');

    foreach (['رياض', 'معلمه', 'فاطمة', 'الرياضيات'] as $typed) {
        foreach (explode(' ', trim(ArabicNormalizer::words($typed))) as $word) {
            expect($stored)->toContain(' '.$word);
        }
    }
});

it('builds whole-word queries for message search', function (): void {
    expect(ArabicNormalizer::wordsQuery('مرحبًا، يا أحمد!'))->toBe('+مرحبا +يا +احمد')
        ->and(ArabicNormalizer::wordsQuery(' ؟ '))->toBeNull();
});
