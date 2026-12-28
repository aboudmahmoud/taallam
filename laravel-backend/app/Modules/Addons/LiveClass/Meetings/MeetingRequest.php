<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Meetings;

use Carbon\CarbonImmutable;

/** What a provider is asked to open (Kotlin `MeetingRequest`). */
final readonly class MeetingRequest
{
    public function __construct(public string $title, public CarbonImmutable $startsAt, public int $durationMinutes, public string $timeZone) {}
}
