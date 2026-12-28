<?php

declare(strict_types=1);

namespace App\Modules\Addons\Canteen\Http\Controllers;

use App\Modules\Addons\Canteen\CanteenService;
use App\Modules\Addons\Inventory\InventoryApi;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M34 canteen (Kotlin `CanteenController`). */
final readonly class CanteenController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(private CanteenService $service, private InventoryApi $inventory) {}

    /** What the canteen sells, for the till and for a family choosing what to block. */
    public function products(): JsonResponse
    {
        return self::json(array_values(array_filter($this->inventory->products(), static fn (array $p): bool => $p['category'] === 'FOOD')));
    }

    public function wallet(string $studentId): JsonResponse
    {
        return self::json($this->service->get(Binding::uuid($studentId)));
    }

    public function configure(Request $request, string $studentId): JsonResponse
    {
        $patch = json_decode($request->getContent(), true);
        if (! is_array($patch) || array_is_list($patch) && $patch !== []) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->configure(Binding::uuid($studentId), $patch));
    }

    public function topUp(Request $request, string $studentId): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['amount'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->topUp(Binding::uuid($studentId), self::money($b['amount'])), 201);
    }

    public function deposit(Request $request, string $studentId): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['amount'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->deposit(
            Binding::uuid($studentId), self::money($b['amount']), Binding::optionalString($b['method'] ?? null) ?? 'CASH', Binding::optionalString($b['reference'] ?? null),
            $request->headers->get('Idempotency-Key'),
        ), 201);
    }

    public function scan(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentQr'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->scan(Binding::string($b['studentQr'])));
    }

    public function purchase(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentQr'], $b['lines'])) {
            throw new MalformedBodyProblem;
        }
        $lines = array_map(static function (mixed $l): array {
            $l = Binding::object($l);
            if (! isset($l['productId'], $l['quantity'])) {
                throw new MalformedBodyProblem;
            }

            return ['productId' => Binding::uuid($l['productId']), 'quantity' => Binding::int($l['quantity']), 'unitPrice' => isset($l['unitPrice']) ? self::money($l['unitPrice']) : null];
        }, Binding::list($b['lines']));

        return self::json($this->service->purchase(Binding::string($b['studentQr']), $lines, $request->headers->get('Idempotency-Key')), 201);
    }

    public function void(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['reason'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->voidPurchase(Binding::uuid($id), Binding::string($b['reason'])));
    }

    /** @return array{amountMinor: int, currency: string} */
    private static function money(mixed $value): array
    {
        $m = Binding::object($value);
        if (! isset($m['amountMinor'], $m['currency'])) {
            throw new MalformedBodyProblem;
        }

        return ['amountMinor' => Binding::int($m['amountMinor']), 'currency' => Binding::string($m['currency'])];
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
