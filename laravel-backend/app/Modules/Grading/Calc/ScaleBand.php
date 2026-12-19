<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;

final readonly class ScaleBand
{
    /** @param array<string, string|null>|null $label */
    public function __construct(public BigDecimal $minPct, public BigDecimal $maxPct, public ?string $letter = null, public ?BigDecimal $gpaPoints = null, public ?array $label = null) {}
}
