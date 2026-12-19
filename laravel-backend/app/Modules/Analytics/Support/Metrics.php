<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Support;

/**
 * Pure analytics arithmetic, kept apart from storage so each rule is tested on its own (Kotlin `Metrics`, AT-9.1,
 * AT-9.2). Marks have two decimals, so levels are worked out exactly in hundredths.
 */
final class Metrics
{
    /** Pass mark used for pass rates and the failing-subject rule, in percent. */
    public const float PASS_PERCENT = 50.0;

    /** Weights of attendance, homework, exams, content views and app usage. */
    public const array ENGAGEMENT_WEIGHTS = ['attendance' => 32.0, 'homework' => 24.0, 'exams' => 24.0, 'contentViews' => 12.0, 'appUsage' => 8.0];

    /**
     * Σ earned / Σ possible in percent, rounded half up to two decimals; null when nothing is counted. ABS and CHEAT count
     * as zero; EXC and unmarked rows are not counted at all.
     *
     * @param  iterable<array{0: string|float|int, 1: string|float|int}>  $marks  [earned, possible]
     */
    public static function percent(iterable $marks): ?float
    {
        $earned = 0;
        $possible = 0;
        foreach ($marks as [$e, $p]) {
            $earned += self::cents($e);
            $possible += self::cents($p);
        }
        if ($possible === 0) {
            return null;
        }
        $num = $earned * 10000;
        $q = $num >= 0 ? intdiv(2 * $num + $possible, 2 * $possible) : -intdiv(-2 * $num + $possible, 2 * $possible);

        return $q / 100;
    }

    public static function cents(string|float|int $v): int
    {
        return (int) round((float) $v * 100);
    }

    public static function round2(float $v): float
    {
        return round($v, 2);
    }

    /** @param list<float> $values */
    public static function mean(array $values): ?float
    {
        return $values === [] ? null : self::round2(array_sum($values) / count($values));
    }

    /**
     * UP or DOWN when the latest point is more than 2 points above or below the mean of the earlier ones.
     *
     * @param  list<float>  $points
     */
    public static function direction(array $points): string
    {
        if (count($points) < 2) {
            return 'FLAT';
        }
        $last = array_pop($points);
        $diff = $last - array_sum($points) / count($points);

        return $diff > 2.0 ? 'UP' : ($diff < -2.0 ? 'DOWN' : 'FLAT');
    }

    /** @return list<string> the ten bucket labels: "0-9" … "80-89", "90-100" */
    public static function buckets(): array
    {
        return array_map(static fn (int $i): string => $i === 9 ? '90-100' : ($i * 10).'-'.($i * 10 + 9), range(0, 9));
    }

    /**
     * Ten buckets of ten points.
     *
     * @param  list<float>  $percents
     * @return list<array{bucket: string, count: int}>
     */
    public static function distribution(array $percents): array
    {
        $counts = array_fill(0, 10, 0);
        foreach ($percents as $p) {
            $counts[self::bucket($p)]++;
        }

        return array_map(static fn (string $label, int $n): array => ['bucket' => $label, 'count' => $n], self::buckets(), $counts);
    }

    public static function bucket(float $percent): int
    {
        return max(0, min(9, (int) floor($percent / 10)));
    }

    // ── mastery

    public static function classification(?float $percent, int $items): string
    {
        return match (true) {
            $percent === null || $items < 3 => 'INSUFFICIENT_DATA',
            $percent >= 75.0 => 'STRENGTH',
            $percent < 50.0 => 'WEAKNESS',
            default => 'ADEQUATE',
        };
    }

    // ── item analysis (R29.1)

    /**
     * Difficulty index p = mean score on the item over all n students; discrimination D = p(upper group) − p(lower
     * group), the groups being the top and bottom 27 % of students by total score (Kelley), at least one student each.
     * `$totals` holds each attempt's total score; ties at the cut keep the order given.
     *
     * @param  list<array{attempt: string|int, score: float, answered: bool, chosen: list<int>}>  $responses
     * @param  array<string|int, float>  $totals
     * @return array{n: int, p: float, d: float, optionCounts: array<int|string, int>, flag: string}
     */
    public static function itemAnalysis(array $responses, array $totals): array
    {
        $n = count($responses);
        if ($n === 0) {
            return ['n' => 0, 'p' => 0.0, 'd' => 0.0, 'optionCounts' => [], 'flag' => 'OK'];
        }
        $p = array_sum(array_column($responses, 'score')) / $n;
        $ranked = $responses;
        usort($ranked, static fn (array $a, array $b): int => ($totals[$b['attempt']] ?? 0.0) <=> ($totals[$a['attempt']] ?? 0.0));
        $g = max(1, (int) round(0.27 * $n));
        $upper = array_sum(array_column(array_slice($ranked, 0, $g), 'score')) / $g;
        $lower = array_sum(array_column(array_slice($ranked, -$g), 'score')) / $g;
        $d = $upper - $lower;
        $options = [];
        foreach ($responses as $r) {
            if (! $r['answered'] || $r['chosen'] === []) {
                $options['blank'] = ($options['blank'] ?? 0) + 1;
            } else {
                foreach ($r['chosen'] as $c) {
                    $options[(string) $c] = ($options[(string) $c] ?? 0) + 1;
                }
            }
        }
        $flag = match (true) {
            $d < 0 => 'NEGATIVE_DISCRIMINATION',
            $p > 0.90 => 'TOO_EASY',
            $p < 0.20 => 'TOO_HARD',
            $d < 0.20 => 'LOW_DISCRIMINATION',
            default => 'OK',
        };

        return ['n' => $n, 'p' => round($p, 4, \RoundingMode::HalfEven), 'd' => round($d, 4, \RoundingMode::HalfEven), 'optionCounts' => $options, 'flag' => $flag];
    }

    // ── engagement (R27.1)

    /**
     * The share of true flags in percent; null where there was nothing to measure.
     *
     * @param  list<bool>  $flags
     */
    public static function share(array $flags): ?float
    {
        return $flags === [] ? null : self::round2(100.0 * count(array_filter($flags)) / count($flags));
    }

    /**
     * Weighted mean of the engagement components there is data for; null with none.
     *
     * @param  array<string, float|null>  $components  keyed as {@see ENGAGEMENT_WEIGHTS}
     */
    public static function engagementScore(array $components): ?float
    {
        return self::composite($components, self::ENGAGEMENT_WEIGHTS);
    }

    // ── teacher evaluation (R28.1)

    /** Results trend: +20 points or more → 100, −20 or less → 0, no change → 50. */
    public static function trendScore(float $deltaPoints): float
    {
        return self::round2(max(0.0, min(100.0, 50.0 + 2.5 * $deltaPoints)));
    }

    /** Grading turnaround: within 3 days → 100, falling linearly to 0 at 14 days. */
    public static function turnaroundScore(float $hours): float
    {
        return self::round2(match (true) {
            $hours <= 72.0 => 100.0,
            $hours >= 336.0 => 0.0,
            default => 100.0 * (336.0 - $hours) / (336.0 - 72.0),
        });
    }

    /** A mean on a 1–5 scale as 0–100. */
    public static function scaleScore(float $mean): float
    {
        return self::round2(max(0.0, min(100.0, ($mean - 1.0) / 4.0 * 100.0)));
    }

    /** Punctuality: present days count fully, late days half, absences not at all (leave days are not counted). */
    public static function punctualityScore(int $present, int $late, int $absent): ?float
    {
        $days = $present + $late + $absent;

        return $days === 0 ? null : self::round2(100.0 * ($present + 0.5 * $late) / $days);
    }

    /**
     * Weighted mean of the components with a score; the weights of missing ones drop out.
     *
     * @param  array<string, float|null>  $scores
     * @param  array<string, float>  $weights
     */
    public static function composite(array $scores, array $weights): ?float
    {
        $sum = 0.0;
        $total = 0.0;
        foreach ($scores as $k => $v) {
            $w = $weights[$k] ?? 0.0;
            if ($v !== null && $w > 0) {
                $sum += $v * $w;
                $total += $w;
            }
        }

        return $total == 0.0 ? null : self::round2($sum / $total);
    }
}
