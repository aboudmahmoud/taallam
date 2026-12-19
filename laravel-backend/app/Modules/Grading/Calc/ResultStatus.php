<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** COMPLETE, INCOMPLETE (a make-up is due) or NO_MARKS. */
enum ResultStatus: string
{
    case Complete = 'COMPLETE';
    case Incomplete = 'INCOMPLETE';
    case NoMarks = 'NO_MARKS';
}
