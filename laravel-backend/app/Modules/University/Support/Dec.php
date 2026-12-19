<?php

declare(strict_types=1);

namespace App\Modules\University\Support;

use App\Platform\Http\Problems\MalformedBodyProblem;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;

/** Exact decimals (credit hours, grade points, GPA) in and out of JSON, as Kotlin's BigDecimal. */
final class Dec
{
    public static function of(mixed $v): BigDecimal
    {
        return match (true) {
            $v instanceof BigNumber => $v->toBigDecimal(),
            is_int($v) => BigDecimal::of($v),
            is_float($v) && is_finite($v) => BigDecimal::of(rtrim(rtrim(sprintf('%.10F', $v), '0'), '.')),
            is_string($v) && is_numeric(trim($v)) => BigDecimal::of(trim($v)),
            default => throw new MalformedBodyProblem,
        };
    }

    /** A JSON number keeping the scale's meaning: whole numbers stay integers, the rest are written with their fraction. */
    public static function json(?BigDecimal $v): int|float|null
    {
        if ($v === null) {
            return null;
        }

        return $v->getScale() === 0 ? $v->toInt() : $v->toFloat();
    }

    public static function plain(BigDecimal $v): string
    {
        return (string) $v->strippedOfTrailingZeros();
    }

    public static function divide(BigDecimal $a, BigDecimal $b): BigDecimal
    {
        return $a->dividedBy($b, 2, RoundingMode::HalfUp);
    }
}
