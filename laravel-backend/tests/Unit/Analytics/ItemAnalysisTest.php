<?php

declare(strict_types=1);

use App\Modules\Analytics\Support\Metrics;

/*
| AT-9.2 (Kotlin ItemAnalysisTest): item analysis on a worked example. Ten students sit a test; their totals rank them
| 1..10. With n = 10 the Kelley groups are round(0.27 × 10) = 3 students each: upper = 1–3, lower = 8–10.
*/

/**
 * @param  list<int>  $correct
 * @return list<array{attempt: int, score: float, answered: bool, chosen: list<int>}>
 */
function itemResponses(array $correct, int $wrong = 2): array
{
    return array_map(static fn (int $s): array => ['attempt' => $s, 'score' => in_array($s, $correct, true) ? 1.0 : 0.0, 'answered' => true,
        'chosen' => [in_array($s, $correct, true) ? 0 : $wrong]], range(1, 10));
}

/** @return array<int, float> student 1 best */
function itemTotals(): array
{
    $t = [];
    foreach (range(1, 10) as $s) {
        $t[$s] = (11 - $s) / 10;
    }

    return $t;
}

it('works out p and D of a good item by hand', function (): void {
    // Correct: 1,2,3,4,5,6,8 → p = 0.7; upper 3/3 = 1.0; lower (8,9,10) 1/3 → D = 0.6667.
    $r = Metrics::itemAnalysis(itemResponses([1, 2, 3, 4, 5, 6, 8]), itemTotals());
    expect($r['n'])->toBe(10)->and($r['p'])->toEqualWithDelta(0.7, 0.0001)->and($r['d'])->toEqualWithDelta(0.6667, 0.0001)
        ->and($r['optionCounts'])->toMatchArray(['0' => 7, '2' => 3])->and($r['flag'])->toBe('OK');
});

it('flags an item the weak get right and the strong miss as discriminating negatively', function (): void {
    $r = Metrics::itemAnalysis(itemResponses([6, 7, 8, 9, 10]), itemTotals());
    expect($r['p'])->toEqualWithDelta(0.5, 0.0001)->and($r['d'])->toEqualWithDelta(-1.0, 0.0001)->and($r['flag'])->toBe('NEGATIVE_DISCRIMINATION');
});

it('flags items that are too easy, too hard or weakly discriminating', function (): void {
    expect(Metrics::itemAnalysis(itemResponses(range(1, 10)), itemTotals())['flag'])->toBe('TOO_EASY');
    $hard = Metrics::itemAnalysis(itemResponses([1]), itemTotals());
    expect([$hard['p'], $hard['flag']])->toBe([0.1, 'TOO_HARD']);
    $flat = Metrics::itemAnalysis(itemResponses([1, 4, 5, 6, 7, 10]), itemTotals());
    expect($flat['d'])->toEqualWithDelta(0.0, 0.0001)->and($flat['flag'])->toBe('LOW_DISCRIMINATION');
});

it('counts partial credit and blanks', function (): void {
    $r = Metrics::itemAnalysis([
        ['attempt' => 'a', 'score' => 0.5, 'answered' => true, 'chosen' => [1, 3]],
        ['attempt' => 'b', 'score' => 0.0, 'answered' => false, 'chosen' => []],
        ['attempt' => 'c', 'score' => 1.0, 'answered' => true, 'chosen' => [1]],
    ], ['a' => 0.6, 'b' => 0.2, 'c' => 0.9]);
    expect($r['p'])->toEqualWithDelta(0.5, 0.0001)->and($r['d'])->toEqualWithDelta(1.0, 0.0001)->and($r['optionCounts'])->toBe(['1' => 2, '3' => 1, 'blank' => 1]);
});

it('counts absences as zero and leaves excused marks out', function (): void {
    expect(Metrics::percent([['6', '10'], ['0', '10']]))->toBe(30.0)
        ->and(Metrics::percent([]))->toBeNull()
        ->and(Metrics::percent([['2', '3']]))->toBe(66.67)
        ->and(Metrics::direction([46.67, 70.0]))->toBe('UP')
        ->and(Metrics::composite(['a' => 80.0, 'b' => null, 'c' => 40.0], ['a' => 30.0, 'b' => 50.0, 'c' => 10.0]))->toBe(70.0)
        ->and(Metrics::turnaroundScore(72.0))->toBe(100.0)
        ->and(Metrics::turnaroundScore(204.0))->toBe(50.0)
        ->and(Metrics::punctualityScore(18, 2, 0))->toBe(95.0)
        ->and(Metrics::distribution([5.0, 95.0, 100.0])[9])->toBe(['bucket' => '90-100', 'count' => 2]);
});
