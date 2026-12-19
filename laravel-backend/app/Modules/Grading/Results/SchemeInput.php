<?php

declare(strict_types=1);

namespace App\Modules\Grading\Results;

use App\Modules\Grading\Calc\AbsentPolicy;
use App\Modules\Grading\Calc\ExcusedPolicy;
use App\Modules\Grading\Calc\RankMethod;
use App\Modules\Grading\Calc\Rounding;
use App\Modules\Grading\Calc\ScaleBand;
use App\Modules\Grading\Calc\ScaleKind;
use App\Modules\Grading\Calc\SchemeCategory;
use Brick\Math\BigDecimal;

/** A grading scheme as written by the client (Kotlin `SchemeDto`). */
final readonly class SchemeInput
{
    /**
     * @param  list<SchemeCategory>  $categories
     * @param  list<ScaleBand>  $bands
     */
    public function __construct(
        public string $academicYearId,
        public ?string $gradeNodeId,
        public ?string $subjectId,
        public ?string $track,
        public ScaleKind $scaleKind,
        public BigDecimal $passThreshold,
        public Rounding $rounding,
        public int $decimals,
        public RankMethod $rankMethod,
        public AbsentPolicy $absentPolicy,
        public ExcusedPolicy $excusedPolicy,
        public array $categories,
        public array $bands,
    ) {}
}
