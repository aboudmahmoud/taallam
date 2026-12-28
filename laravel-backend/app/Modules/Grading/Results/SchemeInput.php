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
use App\Modules\Grading\Support\Num;
use App\Platform\Http\Binding;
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

    /**
     * A scheme from a request body or a template section (Kotlin `SchemeDto` binding); a malformed field is a 400.
     *
     * @param  array<string, mixed>  $b
     */
    public static function fromBody(array $b): self
    {
        return new self(
            self::id($b['academicYearId'] ?? null), self::optionalId($b['gradeNodeId'] ?? null), self::optionalId($b['subjectId'] ?? null), Binding::optionalString($b['track'] ?? null),
            ScaleKind::from(Binding::enum($b['scaleKind'] ?? 'PERCENT', array_column(ScaleKind::cases(), 'value'))),
            isset($b['passThreshold']) ? Num::of($b['passThreshold']) : BigDecimal::of(50),
            Rounding::from(Binding::enum($b['rounding'] ?? 'HALF_UP', array_column(Rounding::cases(), 'value'))),
            isset($b['decimals']) ? Binding::int($b['decimals']) : 2,
            RankMethod::from(Binding::enum($b['rankMethod'] ?? 'COMPETITION', array_column(RankMethod::cases(), 'value'))),
            AbsentPolicy::from(Binding::enum($b['absentPolicy'] ?? 'ZERO', array_column(AbsentPolicy::cases(), 'value'))),
            ExcusedPolicy::from(Binding::enum($b['excusedPolicy'] ?? 'EXCLUDE', array_column(ExcusedPolicy::cases(), 'value'))),
            Schemes::categoriesFromBody(Binding::list($b['categories'] ?? null)),
            Schemes::bandsFromBody(isset($b['bands']) ? Binding::list($b['bands']) : []),
        );
    }

    private static function id(mixed $v): string
    {
        return strtolower(Binding::uuid($v));
    }

    private static function optionalId(mixed $v): ?string
    {
        return $v === null ? null : self::id($v);
    }
}
