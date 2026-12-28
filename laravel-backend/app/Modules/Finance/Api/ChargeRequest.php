<?php

declare(strict_types=1);

namespace App\Modules\Finance\Api;

use Carbon\CarbonImmutable;

/** Charge another module raises against a student (exam appeal fee, tutoring session, event ticket). */
final readonly class ChargeRequest
{
    /**
     * @param  array{ar: string, en: string|null}  $description
     * @param  string  $sourceKey  unique per charge, so a retried call returns the same invoice
     */
    public function __construct(
        public string $studentId,
        public string $feeKind,
        public array $description,
        public int $amountMinor,
        public string $currency,
        public CarbonImmutable $dueOn,
        public string $sourceKey,
    ) {}
}
