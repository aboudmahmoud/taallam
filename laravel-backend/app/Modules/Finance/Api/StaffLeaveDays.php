<?php

declare(strict_types=1);

namespace App\Modules\Finance\Api;

/** Approved leave of one staff member, as days (yyyy-MM-dd) of the requested range. */
final readonly class StaffLeaveDays
{
    /** @param list<string> $days */
    public function __construct(public string $staffId, public bool $paid, public array $days) {}
}
