<?php

declare(strict_types=1);

/* Port of the Kotlin university `RulesTest`: prerequisites, GPA and standing, without a database. */

use App\Modules\University\Rules\Gpa;
use App\Modules\University\Rules\Prerequisite;
use App\Modules\University\Rules\UniversityRules;
use App\Platform\Http\Problems\DomainProblem;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;

function uniParse(string $json): Prerequisite
{
    return Prerequisite::parse(json_decode($json, true), UniversityRules::defaults());
}

/** @return Closure(string): ?BigDecimal */
function uniGrades(string ...$pairs): Closure
{
    $rules = UniversityRules::defaults();
    $map = [];
    foreach ($pairs as $p) {
        [$course, $letter] = explode('=', $p);
        $map[$course] = $rules->points($letter);
    }

    return static fn (string $c): ?BigDecimal => $map[$c] ?? null;
}

/** @return array{courseId: string, termId: string, termIndex: int, credits: BigDecimal, points: BigDecimal} */
function uniAttempt(string $course, int $term, string $points, int $credits = 3): array
{
    return ['courseId' => $course, 'termId' => "term-{$term}", 'termIndex' => $term, 'credits' => BigDecimal::of($credits), 'points' => BigDecimal::of($points)];
}

it('combines and, or and minimum grades', function (): void {
    $p = uniParse('{"all":[{"course":"MATH101","minGrade":"C"},{"any":[{"course":"CS101"},{"course":"CS102"}]}]}');
    expect($p->satisfied(uniGrades('MATH101=C', 'CS102=D')))->toBeTrue()
        ->and($p->satisfied(uniGrades('MATH101=C-', 'CS102=D')))->toBeFalse()
        ->and($p->satisfied(uniGrades('MATH101=A')))->toBeFalse()
        ->and($p->satisfied(uniGrades('MATH101=A', 'CS101=F')))->toBeFalse()
        ->and($p->missing(uniGrades('MATH101=F')))->toBe(['MATH101 (C)', 'CS101 / CS102'])
        ->and($p->courses())->toBe(['MATH101', 'CS101', 'CS102']);
});

it('refuses a malformed rule instead of ignoring it', function (string $json): void {
    expect(fn (): Prerequisite => uniParse($json))->toThrow(DomainProblem::class);
})->with(['{"al":[]}', '{"all":[]}', '{"course":"X","minGrade":"Z"}', '{"course":"X","grade":"C"}', '[]', '{"all":[{"course":"X"}],"any":[{"course":"Y"}]}']);

it('weights the GPA by credit hours and lets a repeat replace the first attempt', function (): void {
    [$x, $y] = [(string) Str::uuid(), (string) Str::uuid()];
    $s = Gpa::standing([uniAttempt($x, 0, '0.0'), uniAttempt($y, 0, '4.0', 1), uniAttempt($x, 1, '3.0')], UniversityRules::defaults());
    expect((string) $s['terms'][0]['gpa'])->toBe('1.00')
        ->and((string) $s['termGpa'])->toBe('3.00')
        ->and((string) $s['cumulativeGpa'])->toBe('3.25')
        ->and((string) $s['attempted'])->toBe('7')
        ->and((string) $s['earned'])->toBe('4')
        ->and($s['standing'])->toBe('GOOD');
});

it('moves from warning to probation to suspension, and the dean\'s list needs enough credits', function (): void {
    $rules = UniversityRules::defaults();
    $low = static fn (int $n): string => Gpa::standing(array_map(static fn (int $t): array => uniAttempt((string) Str::uuid(), $t, '1.5', 12), range(0, $n - 1)), $rules)['standing'];
    expect(array_map($low, [1, 2, 3]))->toBe(['WARNING', 'PROBATION', 'SUSPENDED'])
        ->and(Gpa::standing([uniAttempt('a', 0, '3.7', 12)], $rules)['standing'])->toBe('DEANS_LIST')
        ->and(Gpa::standing([uniAttempt('a', 0, '3.7', 6)], $rules)['standing'])->toBe('GOOD')
        ->and(Gpa::standing([], $rules)['standing'])->toBe('GOOD');
});

it('validates the rules and keeps the defaults for missing fields', function (): void {
    $rules = UniversityRules::fromArray([]);
    expect($rules->toArray()['letters'][0])->toBe(['letter' => 'A+', 'points' => 4.0])->and($rules->toArray()['maxCredits'])->toBe(18);
    $rules->validate();
    expect(fn () => UniversityRules::fromArray(['probationMaxCredits' => 20])->validate())->toThrow(DomainProblem::class)
        ->and(fn () => UniversityRules::fromArray(['letters' => [['letter' => 'A', 'points' => 4], ['letter' => 'A', 'points' => 3]]])->validate())->toThrow(DomainProblem::class)
        ->and(fn () => UniversityRules::fromArray(['suspendAfterTerms' => 1])->validate())->toThrow(DomainProblem::class);
});
