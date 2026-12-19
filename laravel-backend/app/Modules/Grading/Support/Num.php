<?php

declare(strict_types=1);

namespace App\Modules\Grading\Support;

use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;

/** Decimal numbers in and out of grading's JSON: read exactly, written as JSON numbers. */
final class Num
{
    public static function of(mixed $v): BigDecimal
    {
        return match (true) {
            $v instanceof BigNumber => $v->toBigDecimal(),
            is_int($v) => BigDecimal::of($v),
            // A JSON number PHP decoded as a float: its shortest decimal form is what the client wrote.
            is_float($v) && is_finite($v) => BigDecimal::of(self::floatText($v)),
            is_string($v) && is_numeric($v) => BigDecimal::of(trim($v)),
            default => throw new MalformedBodyProblem,
        };
    }

    public static function ofNullable(mixed $v): ?BigDecimal
    {
        return $v === null ? null : self::of($v);
    }

    /** A body field: null when absent. */
    public static function field(mixed $v): ?BigDecimal
    {
        return $v === null ? null : self::of(is_bool($v) ? Binding::int($v) : $v);
    }

    public static function json(BigDecimal|string|null $v): ?float
    {
        return $v === null ? null : (float) (string) $v;
    }

    /** Places after the point once trailing zeros are gone (Java's stripTrailingZeros().scale()). */
    public static function places(BigDecimal $v): int
    {
        return max(0, $v->strippedOfTrailingZeros()->getScale());
    }

    private static function floatText(float $v): string
    {
        // json_encode writes the shortest form that reads back as the same float (serialize_precision -1).
        $s = json_encode($v, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

        return str_contains($s, 'E') || str_contains($s, 'e') ? sprintf('%.17F', $v) : $s;
    }
}
