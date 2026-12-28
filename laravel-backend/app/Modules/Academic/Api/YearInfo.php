<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

use Carbon\CarbonImmutable;

/** An academic year as other modules see it. */
final readonly class YearInfo
{
    /**
     * @param  array<string, string>  $name
     */
    public function __construct(
        public string $id,
        public string $branchId,
        public array $name,
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
        public string $status,
    ) {}
}
