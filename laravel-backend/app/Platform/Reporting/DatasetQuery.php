<?php

declare(strict_types=1);

namespace App\Platform\Reporting;

use Carbon\CarbonImmutable;

/** The days asked for (only for datasets with a date field; otherwise 1970-01-01) and the most rows the caller can use. */
final readonly class DatasetQuery
{
    public function __construct(public CarbonImmutable $from, public CarbonImmutable $to, public int $maxRows) {}
}
