<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\RoundingMode;

/** The rounding of a scheme's results. */
enum Rounding: string
{
    case HalfUp = 'HALF_UP';
    case HalfEven = 'HALF_EVEN';
    case Floor = 'FLOOR';
    case Ceiling = 'CEILING';

    public function mode(): RoundingMode
    {
        return match ($this) {
            self::HalfUp => RoundingMode::HalfUp,
            self::HalfEven => RoundingMode::HalfEven,
            self::Floor => RoundingMode::Floor,
            self::Ceiling => RoundingMode::Ceiling,
        };
    }
}
