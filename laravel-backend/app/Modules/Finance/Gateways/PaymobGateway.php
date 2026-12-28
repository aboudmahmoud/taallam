<?php

declare(strict_types=1);

namespace App\Modules\Finance\Gateways;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * Paymob (Egypt), Kotlin `PaymobGateway`. Checkout uses the Intention API and the Unified Checkout page; the "transaction
 * processed" callback is verified with HMAC-SHA512 over the documented fields in lexicographic key order, compared with the
 * `hmac` query parameter. Credentials come from configuration (environment), never from the repository.
 */
final readonly class PaymobGateway implements PaymentGateway
{
    /** Paymob's transaction-callback HMAC fields, already in lexicographic order. */
    public const array FIELDS = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction', 'id', 'integration_id', 'is_3d_secure',
        'is_auth', 'is_capture', 'is_refunded', 'is_standalone_payment', 'is_voided', 'order.id', 'owner', 'pending',
        'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success',
    ];

    /** @param array<string, int> $integrationIds method => Paymob integration id */
    public function __construct(
        private string $baseUrl,
        private string $secretKey,
        private string $publicKey,
        private string $hmacSecret,
        private array $integrationIds,
    ) {}

    public function key(): string
    {
        return 'paymob';
    }

    public function methods(): array
    {
        return array_keys($this->integrationIds);
    }

    public function checkout(CheckoutRequest $request): CheckoutSession
    {
        $integration = $this->integrationIds[$request->method] ?? throw new GatewayException("No Paymob integration for {$request->method}");
        $parts = preg_split('/\s+/u', trim($request->payer->name), 2) ?: [''];
        $first = $parts[0];
        $last = $parts[1] ?? $parts[0];
        $base = rtrim($this->baseUrl, '/');
        $response = Http::timeout(20)->connectTimeout(10)->withHeaders(['Authorization' => "Token {$this->secretKey}"])->asJson()->post("{$base}/v1/intention/", [
            'amount' => $request->amountMinor,
            'currency' => $request->currency,
            'payment_methods' => [$integration],
            'items' => [['name' => mb_substr($request->description, 0, 50), 'amount' => $request->amountMinor, 'quantity' => 1]],
            'billing_data' => ['first_name' => $first, 'last_name' => $last, 'phone_number' => $request->payer->phone ?? 'NA', 'email' => $request->payer->email ?? 'NA'],
            'special_reference' => $request->merchantRef,
            'notification_url' => $request->notificationUrl,
            'redirection_url' => $request->returnUrl,
            'expiration' => max(60, $request->expiresAt->getTimestamp() - CarbonImmutable::now()->getTimestamp()),
        ]);
        if (! $response->successful()) {
            throw new GatewayException("Paymob intention failed with HTTP {$response->status()}");
        }
        $secret = $response->json('client_secret');
        if (! is_string($secret)) {
            throw new GatewayException('Paymob returned no client_secret');
        }

        return new CheckoutSession("{$base}/unifiedcheckout/?publicKey={$this->publicKey}&clientSecret={$secret}", null);
    }

    public function verify(string $body, array $query, array $headers): ?GatewayNotification
    {
        $received = $query['hmac'] ?? null;
        $doc = Signatures::decode($body);
        $obj = $doc['obj'] ?? null;
        if ($received === null || ! is_array($obj)) {
            return null;
        }
        if (! Signatures::equalHex(Signatures::hmacHex('sha512', $this->hmacSecret, self::concatenated($obj)), $received)) {
            return null;
        }
        $merchantRef = Signatures::at($obj, 'order.merchant_order_id');
        if ($merchantRef === null || is_array($merchantRef)) {
            return null;
        }
        $id = Signatures::text($obj['id'] ?? null);
        $success = Signatures::text($obj['success'] ?? null) === 'true';
        $pending = Signatures::text($obj['pending'] ?? null) === 'true';
        $amount = Signatures::decimal($obj['amount_cents'] ?? null);
        $currency = $obj['currency'] ?? null;

        return new GatewayNotification($id.':'.($pending ? 'pending' : ($success ? 'true' : 'false')), Signatures::text($merchantRef), $id, $success, $pending,
            $amount?->toBigInteger()->toInt() ?? 0, is_string($currency) ? $currency : null);
    }

    /** @param array<array-key, mixed> $obj */
    public static function concatenated(array $obj): string
    {
        return implode('', array_map(static fn (string $path): string => Signatures::text(Signatures::at($obj, $path)), self::FIELDS));
    }
}
