<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** How a result is shown. */
enum ScaleKind: string
{
    case Percent = 'PERCENT';
    case Letter = 'LETTER';
    case Gpa = 'GPA';
    case PassFail = 'PASS_FAIL';
}
