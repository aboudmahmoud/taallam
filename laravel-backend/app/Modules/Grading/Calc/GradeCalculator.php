<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The grade calculation (A16.1, Kotlin `GradeCalculator`): a pure function of a scheme, the assessments of a period and
 * the marks of a group of students (a class in one subject). Results are deterministic and do not depend on the order
 * of the inputs except where stated (LATEST breaks ties by input order).
 *
 * For each student and category:
 * 1. Each assessment of the category gives an item: a mark's value over the assessment's maximum. Marks not entered are
 *    left out. `ABS` follows the absent policy (zero, left out, or the result is INCOMPLETE until a make-up is marked),
 *    `EXC` follows the excused policy (left out or zero), `CHEAT` is always zero.
 * 2. The items are combined by the category's aggregation: the average of percentages, the sum of marks over the sum
 *    of maxima, the best N, all but the lowest N (at least one is always kept), or the latest by date.
 * 3. Categories with no items are dropped and the remaining weights scaled to 100 %, so a term without a project is not
 *    penalised.
 *
 * The percentage is rounded once, at the end, to the scheme's decimals and rounding mode; the letter, GPA points, pass
 * flag, class average and ranks are derived from that rounded value, so what is shown is what is ranked. Ranks use the
 * students with a complete result. Divisions keep 20 significant digits rounded half-even, as Java's MathContext(20).
 */
final class GradeCalculator
{
    private const int PRECISION = 20;

    /**
     * @param  list<CalcAssessment>  $assessments
     * @param  list<CalcMark>  $marks
     * @param  iterable<string>  $students
     */
    public static function compute(SchemeRules $rules, array $assessments, array $marks, iterable $students): GroupResult
    {
        $byCategory = [];
        foreach ($assessments as $a) {
            $byCategory[$a->category->value][] = $a;
        }
        $markOf = [];
        foreach ($marks as $m) {
            $markOf[$m->assessmentId.'|'.$m->studentId] = $m;
        }
        $raw = [];
        $seen = [];
        foreach ($students as $st) {
            if (! isset($seen[$st])) {
                $seen[$st] = true;
                $raw[] = self::student($rules, $byCategory, $markOf, $st);
            }
        }
        $complete = array_values(array_filter($raw, static fn (StudentResult $r): bool => $r->status === ResultStatus::Complete && $r->percent !== null));
        $percents = [];
        foreach ($complete as $r) {
            $percents[$r->studentId] = $r->percent ?? BigDecimal::zero();
        }
        $ranks = self::ranks($rules->rankMethod, $percents);
        $avg = null;
        if ($complete !== []) {
            $sum = BigDecimal::zero();
            foreach ($percents as $p) {
                $sum = $sum->plus($p);
            }
            $avg = self::round($rules, self::div($sum, BigDecimal::of(count($complete))));
        }

        return new GroupResult(array_map(static fn (StudentResult $r): StudentResult => $r->withRank($ranks[$r->studentId] ?? null), $raw), $avg, count($complete));
    }

    /**
     * @param  array<string, list<CalcAssessment>>  $byCategory
     * @param  array<string, CalcMark>  $markOf
     */
    private static function student(SchemeRules $rules, array $byCategory, array $markOf, string $st): StudentResult
    {
        $incomplete = false;
        $earned = BigDecimal::zero();
        $possible = BigDecimal::zero();
        /** @var list<array{SchemeCategory, BigDecimal}> $parts */
        $parts = [];
        foreach ($rules->categories as $cat) {
            /** @var list<array{pct: BigDecimal, earned: BigDecimal, possible: BigDecimal, heldOn: string|null, order: int}> $items */
            $items = [];
            foreach ($byCategory[$cat->key->value] ?? [] as $i => $a) {
                $m = $markOf[$a->id.'|'.$st] ?? null;
                if ($m === null) {
                    continue;
                }
                $here = match ($m->special) {
                    SpecialMark::Cheat => BigDecimal::zero(),
                    SpecialMark::Abs => match ($rules->absentPolicy) {
                        AbsentPolicy::Zero => BigDecimal::zero(),
                        AbsentPolicy::Exclude => null,
                        AbsentPolicy::MakeupRequired => null,
                    },
                    SpecialMark::Exc => $rules->excusedPolicy === ExcusedPolicy::Zero ? BigDecimal::zero() : null,
                    null => $m->value === null ? null : BigDecimal::max(BigDecimal::min($m->value, $a->maxMarks), BigDecimal::zero()),
                };
                if ($m->special === SpecialMark::Abs && $rules->absentPolicy === AbsentPolicy::MakeupRequired) {
                    $incomplete = true;
                }
                if ($here !== null && $a->maxMarks->isPositive()) {
                    $items[] = ['pct' => self::div($here, $a->maxMarks), 'earned' => $here, 'possible' => $a->maxMarks, 'heldOn' => $a->heldOn, 'order' => $i];
                }
            }
            if ($items === []) {
                continue;
            }
            $counted = match ($cat->aggregation) {
                Aggregation::Average, Aggregation::Sum => $items,
                Aggregation::BestOfN => array_slice(self::sorted($items, static fn (array $x, array $y): int => $y['pct']->compareTo($x['pct']) ?: $x['order'] <=> $y['order']), 0, max(1, $cat->n ?? 1)),
                Aggregation::DropLowestN => array_slice(
                    self::sorted($items, static fn (array $x, array $y): int => $x['pct']->compareTo($y['pct']) ?: $x['order'] <=> $y['order']),
                    min(max(0, $cat->n ?? 1), count($items) - 1),
                ),
                // Undated first, then by date, then by input order; the last one wins.
                Aggregation::Latest => array_slice(self::sorted($items, static fn (array $x, array $y): int => [$x['heldOn'] !== null, $x['heldOn'] ?? ''] <=> [$y['heldOn'] !== null, $y['heldOn'] ?? ''] ?: $x['order'] <=> $y['order']), -1),
            };
            $sumEarned = BigDecimal::zero();
            $sumPossible = BigDecimal::zero();
            $sumPct = BigDecimal::zero();
            foreach ($counted as $it) {
                $sumEarned = $sumEarned->plus($it['earned']);
                $sumPossible = $sumPossible->plus($it['possible']);
                $sumPct = $sumPct->plus($it['pct']);
            }
            $pct = $cat->aggregation === Aggregation::Sum ? self::div($sumEarned, $sumPossible) : self::div($sumPct, BigDecimal::of(count($counted)));
            $earned = $earned->plus($sumEarned);
            $possible = $possible->plus($sumPossible);
            $parts[] = [$cat, $pct];
        }
        $hundred = BigDecimal::of(100);
        $weightedSum = BigDecimal::zero();
        $totalWeight = BigDecimal::zero();
        foreach ($parts as [$c, $p]) {
            if ($c->weight->isPositive()) {
                $totalWeight = $totalWeight->plus($c->weight);
                $weightedSum = $weightedSum->plus($c->weight->multipliedBy($p));
            }
        }
        $breakdown = array_map(static fn (array $part): CategoryPart => new CategoryPart($part[0]->key, self::round($rules, $part[1]->multipliedBy($hundred)), $part[0]->weight), $parts);
        if ($incomplete) {
            return new StudentResult($st, ResultStatus::Incomplete, null, $earned, $possible, null, null, null, null, $breakdown);
        }
        if ($totalWeight->isZero()) {
            return new StudentResult($st, ResultStatus::NoMarks, null, $earned, $possible, null, null, null, null, $breakdown);
        }
        $percent = self::round($rules, self::div($weightedSum, $totalWeight)->multipliedBy($hundred));
        $band = self::band($rules->bands, $percent);
        $passed = $percent->isGreaterThanOrEqualTo($rules->passThreshold);
        $letter = in_array($rules->scaleKind, [ScaleKind::Letter, ScaleKind::Gpa], true) ? $band?->letter : null;
        $gpa = $rules->scaleKind === ScaleKind::Gpa ? $band?->gpaPoints : null;

        return new StudentResult($st, ResultStatus::Complete, $percent, $earned, $possible, $letter, $gpa, $passed, null, $breakdown);
    }

    public static function round(SchemeRules $rules, BigDecimal $v): BigDecimal
    {
        return $v->toScale(max(0, min(4, $rules->decimals)), $rules->rounding->mode());
    }

    /**
     * The band containing `$p`; with gaps between bands (85–100, 75–84.99), the highest band starting at or below `$p`.
     *
     * @param  list<ScaleBand>  $bands
     */
    public static function band(array $bands, BigDecimal $p): ?ScaleBand
    {
        $sorted = self::sorted($bands, static fn (ScaleBand $x, ScaleBand $y): int => $y->minPct->compareTo($x->minPct));
        foreach ($sorted as $b) {
            if ($p->isGreaterThanOrEqualTo($b->minPct) && $p->isLessThanOrEqualTo($b->maxPct)) {
                return $b;
            }
        }
        foreach ($sorted as $b) {
            if ($p->isGreaterThanOrEqualTo($b->minPct)) {
                return $b;
            }
        }

        return null;
    }

    /**
     * @param  array<string, BigDecimal>  $percents
     * @return array<string, int>
     */
    public static function ranks(RankMethod $method, array $percents): array
    {
        if ($method === RankMethod::None || $percents === []) {
            return [];
        }
        $entries = [];
        foreach ($percents as $id => $p) {
            $entries[] = [(string) $id, $p];
        }
        $sorted = self::sorted($entries, static fn (array $x, array $y): int => $y[1]->compareTo($x[1]));
        $out = [];
        $dense = 0;
        $previous = null;
        $previousRank = 0;
        foreach ($sorted as $i => [$id, $p]) {
            $same = $previous !== null && $p->isEqualTo($previous);
            if (! $same) {
                $dense++;
            }
            $rank = $method === RankMethod::Dense ? $dense : ($same ? $previousRank : $i + 1);
            $out[$id] = $rank;
            $previous = $p;
            $previousRank = $rank;
        }

        return $out;
    }

    /** `$a / $b` to 20 significant digits, rounded half-even (Java's MathContext(20, HALF_EVEN)). */
    public static function div(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        if ($a->isZero()) {
            return BigDecimal::zero();
        }
        $scale = 60;
        $q = $a->dividedBy($b, $scale, RoundingMode::Down);
        if (! $q->multipliedBy($b)->isEqualTo($a)) {
            // A sticky digit beyond the kept ones, so that rounding below is correct rather than rounded twice.
            $scale++;
            $q = $q->toScale($scale)->plus(BigDecimal::ofUnscaledValue($a->isNegative() !== $b->isNegative() ? -1 : 1, $scale));
        }
        $digits = strlen(ltrim((string) $q->getUnscaledValue()->abs(), '0'));
        if ($digits > self::PRECISION) {
            // Never below scale 0: marks and percentages are far from 20 integer digits.
            $q = $q->toScale(max(0, $scale - ($digits - self::PRECISION)), RoundingMode::HalfEven);
        }

        return $q->strippedOfTrailingZeros();
    }

    /**
     * A stable sort (PHP's usort is stable since 8.0).
     *
     * @template T
     *
     * @param  array<array-key, T>  $items
     * @param  callable(T, T): int  $cmp
     * @return list<T>
     */
    private static function sorted(array $items, callable $cmp): array
    {
        $list = array_values($items);
        usort($list, $cmp);

        return $list;
    }
}
