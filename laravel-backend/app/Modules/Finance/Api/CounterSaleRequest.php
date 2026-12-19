<?php

declare(strict_types=1);

namespace App\Modules\Finance\Api;

/** A sale at the counter (Kotlin `CounterSaleRequest`): books, uniforms, the shop or the canteen. */
final readonly class CounterSaleRequest
{
    /**
     * @param  string  $method  CASH, CARD, TRANSFER, WALLET or CHEQUE; CARD, TRANSFER and CHEQUE need `$reference`
     * @param  array<string, string|null>  $description
     * @param  string  $sourceKey  unique per sale, so a retried call returns the same receipt
     */
    public function __construct(
        public string $branchId,
        public int $amountMinor,
        public string $currency,
        public string $method,
        public ?string $reference,
        public array $description,
        public ?string $studentId,
        public string $sourceKey,
    ) {}
}
