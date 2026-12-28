<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** What an EXC mark counts as. */
enum ExcusedPolicy: string
{
    case Exclude = 'EXCLUDE';
    case Zero = 'ZERO';
}
