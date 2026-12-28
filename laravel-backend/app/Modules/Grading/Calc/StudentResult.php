<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;

final readonly class StudentResult
{
    /** @param list<CategoryPart> $breakdown */
    public function __construct(
        public string $studentId,
        public ResultStatus $status,
        public ?BigDecimal $percent,
        public BigDecimal $earned,
        public BigDecimal $possible,
        public ?string $letter,
        public ?BigDecimal $gpa,
        public ?bool $passed,
        public ?int $rank,
        public array $breakdown,
    ) {}

    public function withRank(?int $rank): self
    {
        return new self($this->studentId, $this->status, $this->percent, $this->earned, $this->possible, $this->letter, $this->gpa, $this->passed, $rank, $this->breakdown);
    }
}
