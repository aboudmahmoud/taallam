<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

/** A verified gateway notification. `$eventKey` identifies one delivery outcome, so redelivery is detected. */
final readonly class GatewayNotification
{
    public function __construct(
        public string $eventKey,
        public string $merchantRef,
        public string $transactionId,
        public bool $success,
        public bool $pending,
        public int $amountMinor,
        public ?string $currency,
    ) {}
}
