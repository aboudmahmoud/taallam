<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** A mark instead of a value: absent, excused, cheating. */
enum SpecialMark: string
{
    case Abs = 'ABS';
    case Exc = 'EXC';
    case Cheat = 'CHEAT';
}
