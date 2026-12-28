<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use Carbon\CarbonImmutable;

/** A seat (or waitlist place) as stored (Kotlin `BookingRow`). */
final readonly class BookingRow
{
    public function __construct(
        public string $id,
        public string $packageId,
        public string $sessionId,
        public string $offeringId,
        public string $learnerId,
        public string $learnerType,
        public ?string $bookedBy,
        public string $status,
        public string $payAt,
        public ?CarbonImmutable $holdExpiresAt,
        public ?CarbonImmutable $waitlistedAt,
        public ?string $invoiceId,
        public int $priceMinor,
        public string $currency,
        public int $shareMinor,
        public int $refundMinor,
        public ?string $cancelReason,
        public CarbonImmutable $createdAt,
    ) {}
}
