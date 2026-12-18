<?php

declare(strict_types=1);

namespace App\Modules\People\Api;

/** Kotlin `PayTerms`: the contract terms in force on a day. */
final readonly class PayTerms
{
    public function __construct(
        public string $staffId,
        public string $branchId,
        public string $payBasis,
        public ?int $monthlyMinor,
        public ?int $perSessionMinor,
        public string $currency,
    ) {}
}
