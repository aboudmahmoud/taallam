<?php

declare(strict_types=1);

use App\Modules\Grading\Calc\AbsentPolicy;
use App\Modules\Grading\Calc\Aggregation;
use App\Modules\Grading\Calc\CalcAssessment;
use App\Modules\Grading\Calc\CalcMark;
use App\Modules\Grading\Calc\CategoryKey;
use App\Modules\Grading\Calc\CategoryPart;
use App\Modules\Grading\Calc\ExcusedPolicy;
use App\Modules\Grading\Calc\GradeCalculator;
use App\Modules\Grading\Calc\GroupResult;
use App\Modules\Grading\Calc\RankMethod;
use App\Modules\Grading\Calc\ResultStatus;
use App\Modules\Grading\Calc\Rounding;
use App\Modules\Grading\Calc\ScaleBand;
use App\Modules\Grading\Calc\ScaleKind;
use App\Modules\Grading\Calc\SchemeCategory;
use App\Modules\Grading\Calc\SchemeRules;
use App\Modules\Grading\Calc\SpecialMark;
use App\Modules\Grading\Calc\StudentResult;
use Brick\Math\BigDecimal;
use Illuminate\Support\Str;

/*
| AT-7.1 (Kotlin GradeCalculationTest): table-driven cases for the grade calculation (weights, best-of-N, drop lowest,
| latest, absent and excused policies, rounding, scales and ranks). Every expected value is worked out by hand in the
| case's name.
*/

const GS1 = '00000000-0000-0000-0000-000000000001';
const GS2 = '00000000-0000-0000-0000-000000000002';
const GS3 = '00000000-0000-0000-0000-000000000003';
const GS4 = '00000000-0000-0000-0000-000000000004';

function gd(string $v): BigDecimal
{
    return BigDecimal::of($v);
}

function gcat(CategoryKey $key, int $weight, Aggregation $agg = Aggregation::Average, ?int $n = null): SchemeCategory
{
    return new SchemeCategory($key, ['ar' => $key->value, 'en' => $key->value], BigDecimal::of($weight), $agg, $n);
}

/**
 * @param  list<SchemeCategory>  $cats
 * @param  list<ScaleBand>  $bands
 */
function grules(array $cats, int $decimals = 2, Rounding $rounding = Rounding::HalfUp, RankMethod $rank = RankMethod::Competition, AbsentPolicy $absent = AbsentPolicy::Zero,
    ExcusedPolicy $excused = ExcusedPolicy::Exclude, ScaleKind $scale = ScaleKind::Percent, string $pass = '50', array $bands = []): SchemeRules
{
    return new SchemeRules($cats, $scale, gd($pass), $rounding, $decimals, $rank, $absent, $excused, $bands);
}

function ga(CategoryKey $key, string $max, ?int $day = null): CalcAssessment
{
    return new CalcAssessment((string) Str::uuid(), $key, gd($max), $day === null ? null : sprintf('2026-10-%02d', $day));
}

function gm(CalcAssessment $a, string $s, ?string $v): CalcMark
{
    return new CalcMark($a->id, $s, $v === null ? null : gd($v));
}

function gsp(CalcAssessment $a, string $s, SpecialMark $special): CalcMark
{
    return new CalcMark($a->id, $s, null, $special);
}

/**
 * @param  list<CalcAssessment>  $as
 * @param  list<CalcMark>  $ms
 * @param  list<string>  $students
 */
function gcompute(SchemeRules $r, array $as, array $ms, array $students = [GS1]): GroupResult
{
    return GradeCalculator::compute($r, $as, $ms, $students);
}

/** One student, one category, the given marks (max 10 each). */
function gsingle(SchemeRules $r, CategoryKey $key, ?string ...$values): StudentResult
{
    $items = array_map(static fn (): CalcAssessment => ga($key, '10'), $values);
    $marks = [];
    foreach ($values as $i => $v) {
        if ($v !== null) {
            $marks[] = gm($items[$i], GS1, $v);
        }
    }

    return gcompute($r, array_values($items), $marks)->of(GS1);
}

function gpct(StudentResult $r): ?string
{
    return $r->percent === null ? null : (string) $r->percent;
}

/** @return list<ScaleBand> */
function letterBands(): array
{
    return [
        new ScaleBand(gd('85'), gd('100'), 'A', gd('4.0')), new ScaleBand(gd('75'), gd('84.99'), 'B', gd('3.0')), new ScaleBand(gd('65'), gd('74.99'), 'C', gd('2.0')),
        new ScaleBand(gd('50'), gd('64.99'), 'D', gd('1.0')), new ScaleBand(gd('0'), gd('49.99'), 'F', gd('0')),
    ];
}

// ── A. one assessment, plain percentage (max 20)
it('A: gives the percentage of one assessment', function (string $value, string $expected): void {
    $x = ga(CategoryKey::Final, '20');
    $r = gcompute(grules([gcat(CategoryKey::Final, 100)]), [$x], [gm($x, GS1, $value)])->of(GS1);
    expect(gpct($r))->toBe($expected)->and($r->earned->isEqualTo($value))->toBeTrue()->and($r->possible->isEqualTo(20))->toBeTrue();
})->with([['0', '0.00'], ['20', '100.00'], ['13', '65.00'], ['17.5', '87.50'], ['19.99', '99.95']]);

// ── B. rounding modes and decimals
it('B: rounds once at the end', function (string $max, string $value, int $decimals, Rounding $mode, string $expected): void {
    $x = ga(CategoryKey::Quiz, $max);
    expect(gpct(gcompute(grules([gcat(CategoryKey::Quiz, 100)], decimals: $decimals, rounding: $mode), [$x], [gm($x, GS1, $value)])->of(GS1)))->toBe($expected);
})->with([
    ['3', '1', 2, Rounding::HalfUp, '33.33'], ['3', '1', 0, Rounding::HalfUp, '33'], ['3', '1', 0, Rounding::Ceiling, '34'],
    ['3', '1', 2, Rounding::Floor, '33.33'], ['3', '2', 2, Rounding::HalfUp, '66.67'], ['3', '2', 2, Rounding::Floor, '66.66'],
    ['3', '2', 1, Rounding::Ceiling, '66.7'], ['3', '2', 0, Rounding::HalfEven, '67'], ['8', '1', 0, Rounding::HalfEven, '12'],
    ['8', '1', 0, Rounding::HalfUp, '13'], ['8', '3', 0, Rounding::HalfEven, '38'], ['8', '3', 0, Rounding::Floor, '37'],
    ['3', '1', 4, Rounding::HalfUp, '33.3333'],
]);

// ── C. weights
function midFinal(int $midW, int $finalW, ?string $mid, ?string $fin, SchemeCategory ...$extra): StudentResult
{
    $mi = ga(CategoryKey::Midterm, '100');
    $fi = ga(CategoryKey::Final, '100');
    $marks = array_values(array_filter([$mid === null ? null : gm($mi, GS1, $mid), $fin === null ? null : gm($fi, GS1, $fin)]));

    return gcompute(grules([gcat(CategoryKey::Midterm, $midW), gcat(CategoryKey::Final, $finalW), ...array_values($extra)]), [$mi, $fi], $marks)->of(GS1);
}

it('C: 40% × 50 + 60% × 100 = 80', function (): void {
    expect(gpct(midFinal(40, 60, '50', '100')))->toBe('80.00');
});
it('C: 40% × 100 + 60% × 0 = 40', function (): void {
    expect(gpct(midFinal(40, 60, '100', '0')))->toBe('40.00');
});
it('C: a category with no assessments is dropped and weights rescale: (40×60 + 40×90) / 80 = 75', function (): void {
    expect(gpct(midFinal(40, 40, '60', '90', gcat(CategoryKey::Project, 20))))->toBe('75.00');
});
it('C: weights need not sum to 100: (1×40 + 3×80) / 4 = 70', function (): void {
    expect(gpct(midFinal(1, 3, '40', '80')))->toBe('70.00');
});
it('C: a zero-weight category does not count', function (): void {
    $mi = ga(CategoryKey::Midterm, '100');
    $be = ga(CategoryKey::Behavior, '10');
    $r = gcompute(grules([gcat(CategoryKey::Midterm, 100), gcat(CategoryKey::Behavior, 0)]), [$mi, $be], [gm($mi, GS1, '70'), gm($be, GS1, '2')])->of(GS1);
    expect(gpct($r))->toBe('70.00')
        ->and(array_map(static fn (CategoryPart $p): array => [$p->key, (string) $p->percent], $r->breakdown))->toBe([[CategoryKey::Midterm, '70.00'], [CategoryKey::Behavior, '20.00']]);
});
it('C: only a zero-weight category has marks → NO_MARKS', function (): void {
    $be = ga(CategoryKey::Behavior, '10');
    $r = gcompute(grules([gcat(CategoryKey::Midterm, 100), gcat(CategoryKey::Behavior, 0)]), [$be], [gm($be, GS1, '9')])->of(GS1);
    expect($r->status)->toBe(ResultStatus::NoMarks)->and($r->percent)->toBeNull();
});
it('C: assessments of a category outside the scheme are ignored', function (): void {
    $mi = ga(CategoryKey::Midterm, '100');
    $hw = ga(CategoryKey::Homework, '10');
    expect(gpct(gcompute(grules([gcat(CategoryKey::Midterm, 100)]), [$mi, $hw], [gm($mi, GS1, '55'), gm($hw, GS1, '10')])->of(GS1)))->toBe('55.00');
});

// ── D. aggregations (quizzes of 10)
it('D: AVERAGE of 5, 7, 9 = 70', function (): void {
    expect(gpct(gsingle(grules([gcat(CategoryKey::Quiz, 100)]), CategoryKey::Quiz, '5', '7', '9')))->toBe('70.00');
});
it('D: SUM weighs by maximum: (5 + 30) / (10 + 30) = 87.5', function (): void {
    $q1 = ga(CategoryKey::Quiz, '10');
    $q2 = ga(CategoryKey::Quiz, '30');
    expect(gpct(gcompute(grules([gcat(CategoryKey::Quiz, 100, Aggregation::Sum)]), [$q1, $q2], [gm($q1, GS1, '5'), gm($q2, GS1, '30')])->of(GS1)))->toBe('87.50');
});
it('D: AVERAGE of the same marks averages percentages: (50 + 100) / 2 = 75', function (): void {
    $q1 = ga(CategoryKey::Quiz, '10');
    $q2 = ga(CategoryKey::Quiz, '30');
    expect(gpct(gcompute(grules([gcat(CategoryKey::Quiz, 100)]), [$q1, $q2], [gm($q1, GS1, '5'), gm($q2, GS1, '30')])->of(GS1)))->toBe('75.00');
});
it('D: BEST_OF_N 2 of 4, 9, 6 = (90 + 60) / 2 = 75; earned 15 of 20', function (): void {
    $r = gsingle(grules([gcat(CategoryKey::Quiz, 100, Aggregation::BestOfN, 2)]), CategoryKey::Quiz, '4', '9', '6');
    expect(gpct($r))->toBe('75.00')->and($r->earned->isEqualTo(15))->toBeTrue()->and($r->possible->isEqualTo(20))->toBeTrue();
});
it('D: BEST_OF_N 5 with only 8 and 6 = 70', function (): void {
    expect(gpct(gsingle(grules([gcat(CategoryKey::Quiz, 100, Aggregation::BestOfN, 5)]), CategoryKey::Quiz, '8', '6')))->toBe('70.00');
});
it('D: BEST_OF_N without n keeps the best one: 90', function (): void {
    expect(gpct(gsingle(grules([gcat(CategoryKey::Quiz, 100, Aggregation::BestOfN)]), CategoryKey::Quiz, '4', '9', '6')))->toBe('90.00');
});
it('D: DROP_LOWEST_N drops the lowest marks but keeps at least one', function (int $n, array $values, string $expected): void {
    expect(gpct(gsingle(grules([gcat(CategoryKey::Quiz, 100, Aggregation::DropLowestN, $n)]), CategoryKey::Quiz, ...$values)))->toBe($expected);
})->with([
    '1 of 4, 9, 6 = 75' => [1, ['4', '9', '6'], '75.00'], '2 of 4, 9, 6 = 90' => [2, ['4', '9', '6'], '90.00'],
    '3 of three keeps the best one: 90' => [3, ['4', '9', '6'], '90.00'], 'never drops a single mark: 40' => [1, ['4'], '40.00'],
]);
it('D: LATEST takes the newest date: 90', function (): void {
    $x1 = ga(CategoryKey::Monthly, '10', 1);
    $x3 = ga(CategoryKey::Monthly, '10', 3);
    $x2 = ga(CategoryKey::Monthly, '10', 2);
    expect(gpct(gcompute(grules([gcat(CategoryKey::Monthly, 100, Aggregation::Latest)]), [$x1, $x3, $x2], [gm($x1, GS1, '4'), gm($x3, GS1, '9'), gm($x2, GS1, '6')])->of(GS1)))->toBe('90.00');
});
it('D: LATEST prefers a dated assessment to an undated one: 30', function (): void {
    $undated = ga(CategoryKey::Monthly, '10');
    $dated = ga(CategoryKey::Monthly, '10', 1);
    expect(gpct(gcompute(grules([gcat(CategoryKey::Monthly, 100, Aggregation::Latest)]), [$dated, $undated], [gm($undated, GS1, '10'), gm($dated, GS1, '3')])->of(GS1)))->toBe('30.00');
});
it('D: LATEST on the same day takes the later one in the list: 80', function (): void {
    $x = ga(CategoryKey::Monthly, '10', 5);
    $y = ga(CategoryKey::Monthly, '10', 5);
    expect(gpct(gcompute(grules([gcat(CategoryKey::Monthly, 100, Aggregation::Latest)]), [$x, $y], [gm($x, GS1, '5'), gm($y, GS1, '8')])->of(GS1)))->toBe('80.00');
});
it('D: aggregations per category, then weights: quizzes best 1 (90) × 30 + final 60 × 70 = 69', function (): void {
    $q1 = ga(CategoryKey::Quiz, '10');
    $q2 = ga(CategoryKey::Quiz, '10');
    $fi = ga(CategoryKey::Final, '100');
    $r = gcompute(grules([gcat(CategoryKey::Quiz, 30, Aggregation::BestOfN, 1), gcat(CategoryKey::Final, 70)]), [$q1, $q2, $fi], [gm($q1, GS1, '9'), gm($q2, GS1, '2'), gm($fi, GS1, '60')])->of(GS1);
    expect(gpct($r))->toBe('69.00');
});

// ── E. absent, excused, cheating, missing
function withSpecial(SchemeRules $r, SpecialMark $special): StudentResult
{
    $x = ga(CategoryKey::Quiz, '10');
    $y = ga(CategoryKey::Quiz, '10');

    return gcompute($r, [$x, $y], [gm($x, GS1, '10'), gsp($y, GS1, $special)])->of(GS1);
}

it('E: ABS with ZERO counts 0: (100 + 0) / 2 = 50', function (): void {
    expect(gpct(withSpecial(grules([gcat(CategoryKey::Quiz, 100)], absent: AbsentPolicy::Zero), SpecialMark::Abs)))->toBe('50.00');
});
it('E: ABS with EXCLUDE is left out: 100', function (): void {
    expect(gpct(withSpecial(grules([gcat(CategoryKey::Quiz, 100)], absent: AbsentPolicy::Exclude), SpecialMark::Abs)))->toBe('100.00');
});
it('E: ABS with MAKEUP_REQUIRED makes the result INCOMPLETE', function (): void {
    $r = withSpecial(grules([gcat(CategoryKey::Quiz, 100)], absent: AbsentPolicy::MakeupRequired), SpecialMark::Abs);
    expect($r->status)->toBe(ResultStatus::Incomplete)->and($r->percent)->toBeNull()->and($r->passed)->toBeNull();
});
it('E: EXC with EXCLUDE is left out: 100', function (): void {
    expect(gpct(withSpecial(grules([gcat(CategoryKey::Quiz, 100)], excused: ExcusedPolicy::Exclude), SpecialMark::Exc)))->toBe('100.00');
});
it('E: EXC with ZERO counts 0: 50', function (): void {
    expect(gpct(withSpecial(grules([gcat(CategoryKey::Quiz, 100)], excused: ExcusedPolicy::Zero), SpecialMark::Exc)))->toBe('50.00');
});
it('E: CHEAT is always 0, whatever the absent policy: 50', function (): void {
    expect(gpct(withSpecial(grules([gcat(CategoryKey::Quiz, 100)], absent: AbsentPolicy::Exclude, excused: ExcusedPolicy::Exclude), SpecialMark::Cheat)))->toBe('50.00');
});
it('E: every mark ABS with EXCLUDE → NO_MARKS', function (): void {
    $x = ga(CategoryKey::Quiz, '10');
    expect(gcompute(grules([gcat(CategoryKey::Quiz, 100)], absent: AbsentPolicy::Exclude), [$x], [gsp($x, GS1, SpecialMark::Abs)])->of(GS1)->status)->toBe(ResultStatus::NoMarks);
});
it('E: a mark not entered is left out: 100', function (): void {
    expect(gpct(gsingle(grules([gcat(CategoryKey::Quiz, 100)]), CategoryKey::Quiz, '10', null)))->toBe('100.00');
});
it('E: a value above the maximum is capped: 100', function (): void {
    expect(gpct(gsingle(grules([gcat(CategoryKey::Quiz, 100)]), CategoryKey::Quiz, '25')))->toBe('100.00');
});
it('E: ABS as zero is the lowest and is dropped: (80 + 60) / 2 = 70', function (): void {
    $x = ga(CategoryKey::Quiz, '10');
    $y = ga(CategoryKey::Quiz, '10');
    $z = ga(CategoryKey::Quiz, '10');
    expect(gpct(gcompute(grules([gcat(CategoryKey::Quiz, 100, Aggregation::DropLowestN, 1)]), [$x, $y, $z], [gm($x, GS1, '8'), gsp($y, GS1, SpecialMark::Abs), gm($z, GS1, '6')])->of(GS1)))->toBe('70.00');
});
it('E: an excluded absence empties a category and the other weights rescale: 80', function (): void {
    $mi = ga(CategoryKey::Midterm, '100');
    $fi = ga(CategoryKey::Final, '100');
    $r = gcompute(grules([gcat(CategoryKey::Midterm, 40), gcat(CategoryKey::Final, 60)], absent: AbsentPolicy::Exclude), [$mi, $fi], [gsp($mi, GS1, SpecialMark::Abs), gm($fi, GS1, '80')])->of(GS1);
    expect(gpct($r))->toBe('80.00');
});
it('E: a student with no marks at all → NO_MARKS, not ranked', function (): void {
    $x = ga(CategoryKey::Quiz, '10');
    $g = gcompute(grules([gcat(CategoryKey::Quiz, 100)]), [$x], [gm($x, GS1, '5')], [GS1, GS2]);
    expect($g->of(GS2)->status)->toBe(ResultStatus::NoMarks)->and($g->of(GS2)->rank)->toBeNull()->and($g->classSize)->toBe(1);
});

// ── F. scales and pass mark
/** @param list<ScaleBand>|null $bands */
function scaled(string $value, ScaleKind $scale, ?array $bands = null, string $pass = '50'): StudentResult
{
    $x = ga(CategoryKey::Final, '100');

    return gcompute(grules([gcat(CategoryKey::Final, 100)], scale: $scale, pass: $pass, bands: $bands ?? letterBands()), [$x], [gm($x, GS1, $value)])->of(GS1);
}

it('F: maps a percentage to its letter, rounded to 2 decimals first', function (string $value, string $letter): void {
    expect(scaled($value, ScaleKind::Letter)->letter)->toBe($letter);
})
    ->with([['90', 'A'], ['85', 'A'], ['84.99', 'B'], ['49.99', 'F'], ['74.995', 'B']]);
it('F: with a gap between bands, 84.5 falls to the band below: B', function (): void {
    expect(scaled('84.5', ScaleKind::Letter, [new ScaleBand(gd('85'), gd('100'), 'A'), new ScaleBand(gd('75'), gd('84'), 'B')])->letter)->toBe('B');
});
it('F: GPA scale gives letter and points: 90 → A, 4.0', function (): void {
    $r = scaled('90', ScaleKind::Gpa);
    expect($r->letter)->toBe('A')->and($r->gpa?->isEqualTo('4.0'))->toBeTrue();
});
it('F: GPA 70 → C, 2.0', function (): void {
    expect(scaled('70', ScaleKind::Gpa)->gpa?->isEqualTo('2.0'))->toBeTrue();
});
it('F: a PERCENT scale shows no letter', function (): void {
    expect(scaled('90', ScaleKind::Percent)->letter)->toBeNull();
});
it('F: 50 passes at 50', function (): void {
    expect(scaled('50', ScaleKind::PassFail)->passed)->toBeTrue();
});
it('F: 49.99 fails at 50', function (): void {
    expect(scaled('49.99', ScaleKind::PassFail)->passed)->toBeFalse();
});
it('F: 59.995 rounds to 60.00 and passes at 60', function (): void {
    expect(scaled('59.995', ScaleKind::PassFail, pass: '60')->passed)->toBeTrue();
});
it('F: PASS_FAIL shows no letter or points', function (): void {
    $r = scaled('90', ScaleKind::PassFail);
    expect($r->letter)->toBeNull()->and($r->gpa)->toBeNull();
});

// ── G. ranks and class figures
/** @param array<string, string|null> $values student => value, null for ABS */
function ggroup(RankMethod $rank, array $values, AbsentPolicy $absent = AbsentPolicy::Zero, int $decimals = 2): GroupResult
{
    $x = ga(CategoryKey::Final, '100');
    $marks = [];
    foreach ($values as $s => $v) {
        $marks[] = $v === null ? gsp($x, (string) $s, SpecialMark::Abs) : gm($x, (string) $s, $v);
    }

    return gcompute(grules([gcat(CategoryKey::Final, 100)], rank: $rank, absent: $absent, decimals: $decimals), [$x], $marks, array_map(strval(...), array_keys($values)));
}

/** @return list<int|null> */
function granks(GroupResult $g, string ...$ids): array
{
    return array_map(static fn (string $id): ?int => $g->of($id)->rank, array_values($ids));
}

it('G: COMPETITION ranks 90, 80, 80, 70 as 1, 2, 2, 4', function (): void {
    expect(granks(ggroup(RankMethod::Competition, [GS1 => '90', GS2 => '80', GS3 => '80', GS4 => '70']), GS1, GS2, GS3, GS4))->toBe([1, 2, 2, 4]);
});
it('G: DENSE ranks 90, 80, 80, 70 as 1, 2, 2, 3', function (): void {
    expect(granks(ggroup(RankMethod::Dense, [GS1 => '90', GS2 => '80', GS3 => '80', GS4 => '70']), GS1, GS2, GS3, GS4))->toBe([1, 2, 2, 3]);
});
it('G: NONE gives no ranks', function (): void {
    expect(array_map(static fn (StudentResult $r): ?int => $r->rank, ggroup(RankMethod::None, [GS1 => '90', GS2 => '80'])->results))->toBe([null, null]);
});
it('G: an INCOMPLETE student is not ranked and not counted', function (): void {
    $g = ggroup(RankMethod::Competition, [GS1 => '90', GS2 => null, GS3 => '70'], absent: AbsentPolicy::MakeupRequired);
    expect($g->of(GS2)->rank)->toBeNull()->and($g->of(GS3)->rank)->toBe(2)->and($g->classSize)->toBe(2)->and((string) $g->classAverage)->toBe('80.00');
});
it('G: class average of 90, 80, 70 = 80.00', function (): void {
    expect((string) ggroup(RankMethod::Competition, [GS1 => '90', GS2 => '80', GS3 => '70'])->classAverage)->toBe('80.00');
});
it('G: class average is rounded like a result: (100 + 50 + 50) / 3 = 66.67', function (): void {
    expect((string) ggroup(RankMethod::Competition, [GS1 => '100', GS2 => '50', GS3 => '50'])->classAverage)->toBe('66.67');
});
it('G: ranks compare rounded results: 1/3 and 33.33/100 tie', function (): void {
    $third = ga(CategoryKey::Quiz, '3');
    $hundred = ga(CategoryKey::Quiz, '100');
    $g = gcompute(grules([gcat(CategoryKey::Quiz, 100)]), [$third, $hundred], [gm($third, GS1, '1'), gm($hundred, GS2, '33.33')], [GS1, GS2]);
    expect(granks($g, GS1, GS2))->toBe([1, 1]);
});
it('G: input order does not change ranks', function (): void {
    $x = ga(CategoryKey::Final, '100');
    $marks = [gm($x, GS1, '60'), gm($x, GS2, '95'), gm($x, GS3, '75')];
    $forward = gcompute(grules([gcat(CategoryKey::Final, 100)]), [$x], $marks, [GS1, GS2, GS3]);
    $backward = gcompute(grules([gcat(CategoryKey::Final, 100)]), [$x], array_reverse($marks), [GS3, GS2, GS1]);
    expect(granks($forward, GS1, GS2, GS3))->toBe(granks($backward, GS1, GS2, GS3))->and($forward->of(GS2)->rank)->toBe(1);
});
it('G: a single student is first of one', function (): void {
    $g = ggroup(RankMethod::Dense, [GS1 => '42']);
    expect($g->of(GS1)->rank)->toBe(1)->and($g->classSize)->toBe(1);
});
it('G: nobody with marks → no average, size 0', function (): void {
    $x = ga(CategoryKey::Final, '100');
    $g = gcompute(grules([gcat(CategoryKey::Final, 100)]), [$x], [], [GS1, GS2]);
    expect($g->classAverage)->toBeNull()->and($g->classSize)->toBe(0);
});
it('G: decimals 0 makes 79.6 and 80.4 tie at 80', function (): void {
    expect(granks(ggroup(RankMethod::Competition, [GS1 => '79.6', GS2 => '80.4'], decimals: 0), GS1, GS2))->toBe([1, 1]);
});

// Beyond the Kotlin cases: divisions keep 20 significant digits like Java's MathContext(20, HALF_EVEN).
it('divides to 20 significant digits, rounded half-even', function (): void {
    expect((string) GradeCalculator::div(gd('1'), gd('3')))->toBe('0.33333333333333333333')
        ->and((string) GradeCalculator::div(gd('2'), gd('3')))->toBe('0.66666666666666666667')
        ->and((string) GradeCalculator::div(gd('200'), gd('3')))->toBe('66.666666666666666667')
        ->and((string) GradeCalculator::div(gd('1'), gd('8')))->toBe('0.125')
        ->and((string) GradeCalculator::div(gd('0'), gd('7')))->toBe('0');
});
