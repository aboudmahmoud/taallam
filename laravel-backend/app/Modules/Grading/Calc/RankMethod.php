<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

/** DENSE gives 1, 2, 2, 3 and COMPETITION 1, 2, 2, 4. */
enum RankMethod: string
{
    case Dense = 'DENSE';
    case Competition = 'COMPETITION';
    case None = 'NONE';
}
