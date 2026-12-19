<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;

final readonly class SchemeCategory
{
    /** @param array<string, string|null> $name */
    public function __construct(public CategoryKey $key, public array $name, public BigDecimal $weight, public Aggregation $aggregation, public ?int $n = null) {}
}
