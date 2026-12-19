<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;

final readonly class CalcAssessment
{
    /** @param string|null $heldOn a date, Y-m-d */
    public function __construct(public string $id, public CategoryKey $category, public BigDecimal $maxMarks, public ?string $heldOn = null) {}
}
