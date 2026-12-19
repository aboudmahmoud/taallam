<?php

declare(strict_types=1);

namespace App\Modules\Finance\Http\Controllers;

use App\Modules\Finance\Payments\OnlinePayments;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Online checkout and the gateways' signed notifications (Kotlin `FinanceController`, online part). */
final readonly class OnlinePaymentsController
{
    public function __construct(private OnlinePayments $online) {}

    /** @return list<array{key: string, methods: list<string>}> */
    public function gateways(): array
    {
        return $this->online->gateways();
    }

    public function start(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $amount = $b['amount'] ?? null;

        return response()->json($this->online->start([
            'invoiceIds' => array_map(Binding::uuid(...), Binding::list($b['invoiceIds'] ?? null)), 'amount' => $amount === null ? null : FeesController::money($amount),
            'gateway' => Binding::string($b['gateway'] ?? null), 'method' => Binding::optionalString($b['method'] ?? null), 'returnUrl' => Binding::string($b['returnUrl'] ?? null),
        ], $request->headers->get('Idempotency-Key')), 201);
    }

    /** Public, authenticated by the gateway's signature (x-permission public-signed). */
    public function webhook(Request $request, string $gateway): Response
    {
        $query = [];
        foreach ($request->query->all() as $k => $v) {
            $query[(string) $k] = is_scalar($v) ? (string) $v : '';
        }
        $headers = [];
        foreach ($request->headers->all() as $k => $v) {
            $headers[strtolower((string) $k)] = (string) ($v[0] ?? '');
        }

        return response()->noContent($this->online->webhook($gateway, $request->getContent(), $query, $headers) ? 200 : 401);
    }
}
