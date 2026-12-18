<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

use Carbon\CarbonImmutable;

/** A term as other modules see it. */
final readonly class TermInfo
{
    /**
     * @param  array<string, string>  $name
     */
    public function __construct(
        public string $id,
        public string $academicYearId,
        public array $name,
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
    ) {}
}
