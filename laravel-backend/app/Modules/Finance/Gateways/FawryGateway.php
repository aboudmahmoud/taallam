<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Fawry (Egypt), Kotlin `FawryGateway`. Kiosk payments get a reference code from the charge API (method PAYATFAWRY), card
 * payments the same API with method CARD; the V2 server notification carries `messageSignature` = SHA-256 of the documented
 * fields followed by the merchant's secure key.
 */
final readonly class FawryGateway implements PaymentGateway
{
    public function __construct(private string $baseUrl, private string $merchantCode, private string $secureKey) {}

    public function key(): string
    {
        return 'fawry';
    }

    public function methods(): array
    {
        return ['KIOSK', 'CARD'];
    }

    public function checkout(CheckoutRequest $request): CheckoutSession
    {
        $method = $request->method === 'KIOSK' ? 'PAYATFAWRY' : 'CARD';
        $amount = Signatures::major($request->amountMinor);
        $profile = $request->merchantRef;
        $signature = Signatures::sha256Hex($this->merchantCode.$request->merchantRef.$profile.$method.$amount.$this->secureKey);
        $phone = $request->payer->phone;
        $response = Http::timeout(20)->connectTimeout(10)->acceptJson()->asJson()->post(rtrim($this->baseUrl, '/').'/ECommerceWeb/Fawry/payments/charge', [
            'merchantCode' => $this->merchantCode,
            'merchantRefNum' => $request->merchantRef,
            'customerProfileId' => $profile,
            'customerName' => $request->payer->name,
            'customerMobile' => $phone === null ? null : (str_starts_with($phone, '+2') ? substr($phone, 2) : $phone),
            'customerEmail' => $request->payer->email,
            'paymentMethod' => $method,
            'amount' => (float) $amount,
            'currencyCode' => $request->currency,
            'description' => $request->description,
            'paymentExpiry' => $request->expiresAt->getTimestampMs(),
            'chargeItems' => [['itemId' => $request->merchantRef, 'description' => $request->description, 'price' => (float) $amount, 'quantity' => 1]],
            'signature' => $signature,
        ]);
        $status = $response->json('statusCode');
        if (! $response->successful() || $status !== 200) {
            Log::warning('Fawry charge failed', ['http' => $response->status(), 'status' => $status]);
            throw new GatewayException('Fawry charge failed');
        }
        $redirect = $response->json('nextAction.redirectUrl');
        $reference = $response->json('referenceNumber');

        return new CheckoutSession(is_string($redirect) ? $redirect : null, is_scalar($reference) ? (string) $reference : null);
    }

    public function verify(string $body, array $query, array $headers): ?GatewayNotification
    {
        $n = Signatures::decode($body);
        $received = $n['messageSignature'] ?? null;
        if ($n === null || ! is_string($received)) {
            return null;
        }
        $s = static fn (string $k): string => Signatures::text($n[$k] ?? null);
        $paymentAmount = Signatures::decimal($n['paymentAmount'] ?? null);
        $orderAmount = Signatures::decimal($n['orderAmount'] ?? null);
        if (! $paymentAmount instanceof BigDecimal || ! $orderAmount instanceof BigDecimal) {
            return null;
        }
        $expected = Signatures::sha256Hex(
            $s('fawryRefNumber').$s('merchantRefNumber').$paymentAmount->toScale(2, RoundingMode::HalfUp).$orderAmount->toScale(2, RoundingMode::HalfUp)
            .$s('orderStatus').$s('paymentMethod').$s('paymentRefrenceNumber').$this->secureKey,
        );
        if (! Signatures::equalHex($expected, $received)) {
            return null;
        }
        $status = $s('orderStatus');

        return new GatewayNotification(
            $s('fawryRefNumber').':'.$status, $s('merchantRefNumber'), $s('fawryRefNumber'), $status === 'PAID', $status === 'UNPAID' || $status === 'NEW',
            $paymentAmount->withPointMovedRight(2)->toScale(0, RoundingMode::HalfUp)->toInt(), null,
        );
    }
}
