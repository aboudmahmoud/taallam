<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

/**
 * Port for online payment providers (Kotlin `PaymentGateway`, ADR-0015). Adapters never see more personal data than the
 * payer's contact. Extra gateways are tagged with {@see self::TAG}.
 */
interface PaymentGateway
{
    public const string TAG = 'finance.payment-gateways';

    public function key(): string;

    /** @return list<string> the online methods (CARD, WALLET, KIOSK) this gateway is configured to take */
    public function methods(): array;

    public function checkout(CheckoutRequest $request): CheckoutSession;

    /**
     * Verifies the notification's signature; null when it is missing or wrong (the endpoint answers 401).
     *
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers  lower-case names
     */
    public function verify(string $body, array $query, array $headers): ?GatewayNotification;
}
