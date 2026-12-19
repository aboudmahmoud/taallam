<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Exams;

use InvalidArgumentException;

/**
 * SplitMix64 (Steele, Lea & Flood 2014), bit for bit as Kotlin's `SplitMix64` on signed 64-bit longs, so a variant can
 * be rebuilt from its seed and give the same order (R12.3). PHP integers overflow to floats on + and *, so both are
 * done on 16-bit limbs and wrap modulo 2^64 like the JVM. Not for secrets.
 */
final class SplitMix64
{
    private const int GAMMA = -0x61C8864680B583EB; // 0x9E3779B97F4A7C15

    private const int MIX1 = -0x40A7B892E31B1A47; // 0xBF58476D1CE4E5B9

    private const int MIX2 = -0x6B2FB644ECCEEE15; // 0x94D049BB133111EB

    public function __construct(private int $state) {}

    public function next(): int
    {
        $this->state = self::add($this->state, self::GAMMA);
        $z = $this->state;
        $z = self::mul($z ^ self::ushr($z, 30), self::MIX1);
        $z = self::mul($z ^ self::ushr($z, 27), self::MIX2);

        return $z ^ self::ushr($z, 31);
    }

    /** Uniform in [0, bound) by rejection, so shuffles carry no modulo bias. */
    public function nextInt(int $bound): int
    {
        if ($bound <= 0) {
            throw new InvalidArgumentException('bound must be positive');
        }
        $limit = PHP_INT_MAX - (PHP_INT_MAX % $bound);
        while (true) {
            $r = self::ushr($this->next(), 1);
            if ($r < $limit) {
                return $r % $bound;
            }
        }
    }

    /**
     * Fisher–Yates; returns a new list.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @return list<T>
     */
    public function shuffled(array $items): array
    {
        $out = $items;
        for ($i = count($out) - 1; $i >= 1; $i--) {
            $j = $this->nextInt($i + 1);
            [$out[$i], $out[$j]] = [$out[$j], $out[$i]];
        }

        // Swapping keeps the keys 0..n-1; array_values only restores the list type.
        return array_values($out);
    }

    /** Kotlin `ushr`: shift right filling with zeros. */
    public static function ushr(int $v, int $n): int
    {
        return $n === 0 ? $v : ($v >> $n) & (PHP_INT_MAX >> ($n - 1));
    }

    /** `a + b` modulo 2^64, as a signed long. */
    public static function add(int $a, int $b): int
    {
        $lo = ($a & 0xFFFFFFFF) + ($b & 0xFFFFFFFF);
        $hi = (($a >> 32) & 0xFFFFFFFF) + (($b >> 32) & 0xFFFFFFFF) + ($lo >> 32);

        return (($hi & 0xFFFFFFFF) << 32) | ($lo & 0xFFFFFFFF);
    }

    /** `a * b` modulo 2^64, as a signed long. */
    public static function mul(int $a, int $b): int
    {
        $x = [$a & 0xFFFF, ($a >> 16) & 0xFFFF, ($a >> 32) & 0xFFFF, ($a >> 48) & 0xFFFF];
        $y = [$b & 0xFFFF, ($b >> 16) & 0xFFFF, ($b >> 32) & 0xFFFF, ($b >> 48) & 0xFFFF];
        $r = [0, 0, 0, 0];
        for ($i = 0; $i < 4; $i++) {
            for ($j = 0; $i + $j < 4; $j++) {
                $r[$i + $j] += $x[$i] * $y[$j];
            }
        }
        // Carry 16 bits at a time; each limb stays far below 2^63.
        for ($k = 0; $k < 3; $k++) {
            $r[$k + 1] += $r[$k] >> 16;
            $r[$k] &= 0xFFFF;
        }
        $r[3] &= 0xFFFF;

        return ($r[3] << 48) | ($r[2] << 32) | ($r[1] << 16) | $r[0];
    }
}
