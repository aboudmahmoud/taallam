<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/** A tutoring offering as stored (Kotlin `OfferingRow`). */
final readonly class OfferingRow
{
    /**
     * @param  array{ar: string, en: string|null}  $title
     * @param  array{ar: string, en: string|null}|null  $description
     */
    public function __construct(
        public string $id,
        public string $branchId,
        public string $subjectId,
        public ?string $gradeNodeId,
        public string $teacherId,
        public array $title,
        public ?array $description,
        public string $pricing,
        public int $priceMinor,
        public string $currency,
        public int $capacity,
        public string $sharePct,
        public bool $openToExternal,
        public int $fullRefundHours,
        public int $partialRefundHours,
        public string $partialRefundPct,
        public string $status,
        public int $version,
    ) {}
}
