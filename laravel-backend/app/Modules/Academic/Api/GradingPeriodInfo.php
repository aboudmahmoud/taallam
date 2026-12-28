<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

use Carbon\CarbonImmutable;

/** A grading period (MONTH, TERM, YEAR …) of a year; results are computed per period. */
final readonly class GradingPeriodInfo
{
    /**
     * @param  array<string, string>  $name
     */
    public function __construct(
        public string $id,
        public string $academicYearId,
        public ?string $termId,
        public string $kind,
        public array $name,
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
    ) {}
}
