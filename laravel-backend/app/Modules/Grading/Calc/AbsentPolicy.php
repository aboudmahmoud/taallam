<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** What an ABS mark counts as. */
enum AbsentPolicy: string
{
    case Zero = 'ZERO';
    case Exclude = 'EXCLUDE';
    case MakeupRequired = 'MAKEUP_REQUIRED';
}
