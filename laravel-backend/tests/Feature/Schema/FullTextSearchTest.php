<?php

declare(strict_types=1);

use App\Platform\Search\ArabicNormalizer;
use App\Platform\Search\SearchMatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Schema;

/*
| FULLTEXT search (P02-T07, 04 §4.7) against PostgreSQL's semantics: `w1:* & w2:*` over
| platform.search_words — every word typed starts a word of the name. InnoDB applies
| FULLTEXT changes at commit, so these rows are committed and removed again (no
| RefreshDatabase transaction).
*/

const FT_TENANT = '0190a4c2-0000-7000-8000-0000000007a1';

beforeEach(function (): void {
    $this->migrateOnce();
    DB::table('people_student')->where('tenant_id', FT_TENANT)->delete();
});

afterEach(fn () => DB::table('people_student')->where('tenant_id', FT_TENANT)->delete());

/** @param array<string, string> $names name => code */
function students(array $names): void
{
    $sample = array_map(fn (mixed $v): mixed => is_array($v) && isset($v['__json__']) ? $v['__json__'] : $v, Schema::flyway()['people_student']['sample']);
    DB::statement('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ($names as $name => $code) {
            DB::table('people_student')->insert([
                ...$sample,
                'id' => (string) Str::uuid7(),
                'tenant_id' => FT_TENANT,
                'full_name' => json_encode(['ar' => $name], JSON_UNESCAPED_UNICODE),
                'student_code' => $code,
                // what student_search_idx indexed: search_words(name.ar || ' ' || name.en || ' ' || code)
                'search_words' => ArabicNormalizer::words($name.' '.' '.$code),
            ]);
        }
    } finally {
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }
}

/** @return list<string> codes MySQL finds */
function found(string $query): array
{
    $boolean = ArabicNormalizer::prefixQuery($query);
    if ($boolean === null) {
        return [];
    }

    return DB::table('people_student')->where('tenant_id', FT_TENANT)
        ->whereRaw('match (search_words) against (? in boolean mode)', [$boolean])
        ->orderBy('student_code')->pluck('student_code')->all();
}

/**
 * @param  array<string, string>  $names  name => code
 * @return list<string> codes PostgreSQL's `search_vector @@ search_query` finds
 */
function expectedByPostgres(string $query, array $names): array
{
    $typed = array_filter(explode(' ', ArabicNormalizer::words($query)));
    $codes = [];
    foreach ($names as $name => $code) {
        $words = array_filter(explode(' ', ArabicNormalizer::words($name.' '.' '.$code)));
        $all = array_reduce($typed, fn (bool $ok, string $t): bool => $ok && array_filter($words, fn (string $w): bool => str_starts_with($w, $t)) !== [], true);
        if ($all && $typed !== []) {
            $codes[] = $code;
        }
    }
    sort($codes);

    return $codes;
}

const FT_NAMES = [
    'محمد أحمد السيد' => 'STU-001',
    'مُحَمَّد علي حسن' => 'STU-002',
    'فاطمة الزهراء محمود' => 'STU-003',
    'عبد الرحمن إبراهيم' => 'STU-004',
    'Will Hunter' => 'STU-005',
    'رانيا مصطفى' => 'STU-006',
    'يحيى عائشة مؤمن' => 'STU-007',
];

it('finds what PostgreSQL finds', function (string $query): void {
    students(FT_NAMES);

    expect(found($query))->toBe(expectedByPostgres($query, FT_NAMES));
})->with([
    'محمد', 'مُحمّد', 'محمد احمد', 'فاطمه', 'زهراء', 'الزهراء', 'رحمن', 'ابراهيم', 'إبراهيم', 'مصطفي', 'مصطفى', 'يحيي',
    'عايشه', 'مومن', 'will', 'hunt', 'stu', 'stu-005', 'محمود', 'سيد', 'غير موجود',
]);

it('indexes words InnoDB would drop as stopwords', function (): void {
    students(['Will Hunter' => 'STU-005']);

    expect(found('will'))->toBe(['STU-005']);
});

it('finds one- and two-letter words where the server indexes them', function (): void {
    if ((int) DB::selectOne('select @@innodb_ft_min_token_size as size')->size !== 1) {
        $this->markTestSkipped('needs innodb_ft_min_token_size=1 (04 §2), a server setting made in CI and deployment');
    }
    students(['علي بن أبي طالب' => 'STU-010']);

    expect(found('بن'))->toBe(['STU-010'])
        ->and(found('ع'))->toBe(['STU-010']);
});

it('has the four FULLTEXT indexes of the PostgreSQL search', function (): void {
    foreach (Schema::flyway() as $table => $definition) {
        if ($definition['fulltext'] === null) {
            continue;
        }
        $index = DB::selectOne(
            'select index_type as type, column_name as col from information_schema.statistics where table_schema = database() and table_name = ? and index_name = ?',
            [$table, $definition['fulltext']],
        );
        expect($index?->type)->toBe('FULLTEXT', "{$table}.{$definition['fulltext']}")
            ->and($index?->col)->toBe('search_words');
    }
});

it('narrows the word search with the index and finds exactly what the LIKE alone finds', function (string $query): void {
    students(FT_NAMES);
    $search = fn (): array => SearchMatch::where(DB::table('people_student')->where('tenant_id', FT_TENANT), 'search_words', $query)
        ->orderBy('student_code')->pluck('student_code')->all();
    config(['taallam.search.fulltext' => false]);
    $plain = $search();
    config(['taallam.search.fulltext' => true]);

    expect($search())->toBe($plain)->and($plain)->toBe(expectedByPostgres($query, FT_NAMES));
})->with(['محمد', 'محمد احمد', 'فاطمه', 'رحمن', 'will', 'hunt', 'stu-005', 'مو', 'غير موجود']);
