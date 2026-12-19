<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;

final readonly class CalcMark
{
    public function __construct(public string $assessmentId, public string $studentId, public ?BigDecimal $value, public ?SpecialMark $special = null) {}
}
