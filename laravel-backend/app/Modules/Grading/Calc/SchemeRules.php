<?php

declare(strict_types=1);

namespace App\Modules\Grading\Calc;

use Brick\Math\BigDecimal;

/** The parts of a grading scheme the calculation needs (R16.1, R16.2). */
final readonly class SchemeRules
{
    public BigDecimal $passThreshold;

    /**
     * @param  list<SchemeCategory>  $categories
     * @param  list<ScaleBand>  $bands
     */
    public function __construct(
        public array $categories,
        public ScaleKind $scaleKind = ScaleKind::Percent,
        ?BigDecimal $passThreshold = null,
        public Rounding $rounding = Rounding::HalfUp,
        public int $decimals = 2,
        public RankMethod $rankMethod = RankMethod::Competition,
        public AbsentPolicy $absentPolicy = AbsentPolicy::Zero,
        public ExcusedPolicy $excusedPolicy = ExcusedPolicy::Exclude,
        public array $bands = [],
    ) {
        $this->passThreshold = $passThreshold ?? BigDecimal::of(50);
    }
}
