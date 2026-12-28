<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** How the items of a category are combined. */
enum Aggregation: string
{
    case Average = 'AVERAGE';
    case Sum = 'SUM';
    case BestOfN = 'BEST_OF_N';
    case DropLowestN = 'DROP_LOWEST_N';
    case Latest = 'LATEST';
}
