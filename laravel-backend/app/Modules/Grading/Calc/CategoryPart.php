<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;

final readonly class CategoryPart
{
    public function __construct(public CategoryKey $key, public BigDecimal $percent, public BigDecimal $weight) {}
}
