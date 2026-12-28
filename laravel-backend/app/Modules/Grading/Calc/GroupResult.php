<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;
use LogicException;

final readonly class GroupResult
{
    /** @param list<StudentResult> $results */
    public function __construct(public array $results, public ?BigDecimal $classAverage, public int $classSize) {}

    public function of(string $studentId): StudentResult
    {
        foreach ($this->results as $r) {
            if ($r->studentId === $studentId) {
                return $r;
            }
        }

        throw new LogicException("No result for {$studentId}");
    }
}
