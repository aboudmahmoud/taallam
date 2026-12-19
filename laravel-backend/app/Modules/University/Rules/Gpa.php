<?php

declare(strict_types=1);

namespace App\Modules\University\Rules;

use App\Modules\University\Support\Dec;
use Brick\Math\BigDecimal;

/**
 * Term and cumulative GPA and the standing that follows from them (Kotlin `Gpa`). Pure, so it can be tested and recomputed
 * any time. An attempt is one finished course: `{courseId, termId, termIndex, credits, points}`.
 *
 * @phpstan-type Attempt array{courseId: string, termId: string, termIndex: int, credits: BigDecimal, points: BigDecimal}
 * @phpstan-type TermGpa array{termId: string, gpa: BigDecimal, credits: BigDecimal, cumulativeGpa: BigDecimal}
 * @phpstan-type Standing array{termGpa: BigDecimal|null, cumulativeGpa: BigDecimal|null, attempted: BigDecimal, earned: BigDecimal, standing: string, terms: list<TermGpa>}
 */
final class Gpa
{
    /**
     * @param  list<Attempt>  $attempts
     * @return Standing
     */
    public static function standing(array $attempts, UniversityRules $rules): array
    {
        $byTerm = [];
        foreach ($attempts as $a) {
            $byTerm[$a['termIndex']][] = $a;
        }
        ksort($byTerm);
        $terms = [];
        foreach ($byTerm as $index => $of) {
            $upTo = array_values(array_filter($attempts, static fn (array $a): bool => $a['termIndex'] <= $index));
            $terms[] = [
                'termId' => $of[0]['termId'], 'gpa' => self::gpa($of) ?? BigDecimal::zero(), 'credits' => self::sum($of),
                'cumulativeGpa' => self::gpa(self::counted($upTo, $rules->repeatPolicy)) ?? BigDecimal::zero(),
            ];
        }
        $last = $terms === [] ? null : $terms[count($terms) - 1];
        $below = 0;
        foreach (array_reverse($terms) as $t) {
            if (! $t['cumulativeGpa']->isLessThan($rules->goodStandingGpa)) {
                break;
            }
            $below++;
        }
        $standing = match (true) {
            $last === null => 'GOOD',
            $below >= $rules->suspendAfterTerms => 'SUSPENDED',
            $below >= 2 => 'PROBATION',
            $below === 1 => 'WARNING',
            $last['gpa']->isGreaterThanOrEqualTo($rules->deansListGpa) && $last['credits']->isGreaterThanOrEqualTo($rules->deansListMinCredits) => 'DEANS_LIST',
            default => 'GOOD',
        };
        $earned = [];
        foreach ($attempts as $a) {
            if ($a['points']->isPositive() && ! isset($earned[$a['courseId']])) {
                $earned[$a['courseId']] = $a;
            }
        }

        return [
            'termGpa' => $last['gpa'] ?? null, 'cumulativeGpa' => $last['cumulativeGpa'] ?? null, 'attempted' => self::sum($attempts),
            'earned' => self::sum(array_values($earned)), 'standing' => $standing, 'terms' => $terms,
        ];
    }

    /**
     * @param  TermGpa  $t
     * @return array<string, mixed>
     */
    public static function termJson(array $t): array
    {
        return ['termId' => $t['termId'], 'gpa' => Dec::json($t['gpa']), 'credits' => Dec::json($t['credits']), 'cumulativeGpa' => Dec::json($t['cumulativeGpa'])];
    }

    /** @param  list<Attempt>  $of */
    private static function gpa(array $of): ?BigDecimal
    {
        $credits = self::sum($of);
        if ($credits->isZero()) {
            return null;
        }
        $weighted = BigDecimal::zero();
        foreach ($of as $a) {
            $weighted = $weighted->plus($a['points']->multipliedBy($a['credits']));
        }

        return Dec::divide($weighted, $credits);
    }

    /** @param  list<Attempt>  $of */
    private static function sum(array $of): BigDecimal
    {
        $s = BigDecimal::zero();
        foreach ($of as $a) {
            $s = $s->plus($a['credits']);
        }

        return $s;
    }

    /**
     * The attempts that count: all of them, or one per course when it was repeated.
     *
     * @param  list<Attempt>  $of
     * @return list<Attempt>
     */
    private static function counted(array $of, string $policy): array
    {
        if ($policy === 'ALL') {
            return $of;
        }
        $pick = [];
        foreach ($of as $a) {
            $c = $pick[$a['courseId']] ?? null;
            $better = $c === null || ($policy === 'LATEST' ? $a['termIndex'] > $c['termIndex'] : $a['points']->isGreaterThan($c['points']));
            if ($better) {
                $pick[$a['courseId']] = $a;
            }
        }

        return array_values($pick);
    }
}
