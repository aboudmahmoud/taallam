<?php

declare(strict_types=1);

namespace App\Modules\Addons\Inventory\Http\Controllers;

use App\Modules\Addons\Inventory\PosService;
use App\Modules\Addons\Inventory\StockService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M34 inventory and point of sale (Kotlin `InventoryController`). */
final readonly class InventoryController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(private StockService $stock, private PosService $pos) {}

    public function products(): JsonResponse
    {
        return self::json($this->stock->list());
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->stock->save(null, self::product($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return self::json($this->stock->save(Binding::uuid($id), self::product($request)));
    }

    public function delete(string $id): Response
    {
        $this->stock->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function move(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['productId'], $b['kind'], $b['quantity'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->stock->move(Binding::uuid($b['productId']), Binding::string($b['kind']), Binding::int($b['quantity']), Binding::optionalString($b['note'] ?? null)), 201);
    }

    public function sales(Request $request): JsonResponse
    {
        $day = $request->query('day');
        if ($day !== null && ! is_string($day)) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->pos->list($day === null ? null : Binding::date($day)));
    }

    public function sell(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['lines'], $b['method'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->pos->sell([
            'branchId' => Binding::optionalUuid($b['branchId'] ?? null), 'studentId' => Binding::optionalUuid($b['studentId'] ?? null), 'lines' => self::lines($b['lines']),
            'method' => Binding::string($b['method']), 'reference' => Binding::optionalString($b['reference'] ?? null),
            'chargeToLedger' => Binding::optionalBool($b['chargeToLedger'] ?? null) ?? false, 'total' => isset($b['total']) ? self::money($b['total']) : null,
        ], $request->headers->get('Idempotency-Key')), 201);
    }

    public function void(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['reason'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->pos->void(Binding::uuid($id), Binding::string($b['reason'])));
    }

    /** @return list<array{productId: string, quantity: int, unitPrice: array{amountMinor: int, currency: string}|null}> */
    public static function lines(mixed $value): array
    {
        return array_map(static function (mixed $l): array {
            $l = Binding::object($l);
            if (! isset($l['productId'], $l['quantity'])) {
                throw new MalformedBodyProblem;
            }

            return ['productId' => Binding::uuid($l['productId']), 'quantity' => Binding::int($l['quantity']), 'unitPrice' => isset($l['unitPrice']) ? self::money($l['unitPrice']) : null];
        }, Binding::list($value));
    }

    /** @return array{amountMinor: int, currency: string} */
    public static function money(mixed $value): array
    {
        $m = Binding::object($value);
        if (! isset($m['amountMinor'], $m['currency'])) {
            throw new MalformedBodyProblem;
        }

        return ['amountMinor' => Binding::int($m['amountMinor']), 'currency' => Binding::string($m['currency'])];
    }

    /** @return array{sku: string, barcode: string|null, name: array{ar: string, en: string|null}, category: string|null, price: array{amountMinor: int, currency: string}, reorderLevel: int|null, allergens: list<string>} */
    private static function product(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['sku'], $b['name'], $b['price'])) {
            throw new MalformedBodyProblem;
        }

        return [
            'sku' => Binding::string($b['sku']), 'barcode' => Binding::optionalString($b['barcode'] ?? null), 'name' => Binding::text($b['name']),
            'category' => Binding::optionalString($b['category'] ?? null), 'price' => self::money($b['price']), 'reorderLevel' => Binding::optionalInt($b['reorderLevel'] ?? null),
            'allergens' => array_map(Binding::string(...), isset($b['allergens']) ? Binding::list($b['allergens']) : []),
        ];
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
