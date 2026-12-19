<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Api;

/** Start of the first and end of the last lesson period of a school day (HH:MM). */
final readonly class SchoolDay
{
    public function __construct(public string $startsAt, public string $endsAt) {}
}
