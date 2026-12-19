<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

use Carbon\CarbonImmutable;

final readonly class CheckoutRequest
{
    /**
     * @param  string  $merchantRef  our reference for the payment (unique, ≤ 32 chars); the gateway echoes it in notifications
     * @param  string  $method  CARD, WALLET or KIOSK
     */
    public function __construct(
        public string $merchantRef,
        public int $amountMinor,
        public string $currency,
        public string $method,
        public string $returnUrl,
        public string $notificationUrl,
        public PayerInfo $payer,
        public string $description,
        public CarbonImmutable $expiresAt,
    ) {}
}
