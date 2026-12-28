<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

use Carbon\CarbonImmutable;

/** An institution calendar entry; branchIds null = every branch. */
final readonly class CalendarEventInfo
{
    /**
     * @param  array<string, string>  $title
     * @param  list<string>|null  $branchIds
     */
    public function __construct(
        public string $id,
        public string $kind,
        public array $title,
        public CarbonImmutable $startsOn,
        public CarbonImmutable $endsOn,
        public ?array $branchIds,
    ) {}
}
