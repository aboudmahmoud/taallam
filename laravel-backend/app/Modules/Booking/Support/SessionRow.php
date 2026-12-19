<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use Carbon\CarbonImmutable;

/** A tutoring session as stored (Kotlin `SessionRow`). */
final readonly class SessionRow
{
    public function __construct(
        public string $id,
        public string $offeringId,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public ?string $roomId,
        public ?string $onlineUrl,
        public string $status,
    ) {}
}
