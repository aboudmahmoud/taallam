<?php

declare(strict_types=1);

namespace App\Modules\Addons\Inventory;

/**
 * Public interface of the inventory add-on, for the canteen: products, prices and the sale rows a till records through
 * (Kotlin: the canteen uses `StockService` and `PosService` inside the one addons module). Runs inside the caller's
 * transaction where it writes.
 *
 * @phpstan-import-type Product from StockService
 * @phpstan-import-type Line from StockService
 * @phpstan-import-type Priced from StockService
 * @phpstan-import-type Sale from PosService
 */
final readonly class InventoryApi
{
    public function __construct(private StockService $stock, private PosService $pos) {}

    /** @return list<Product> */
    public function products(): array
    {
        return $this->stock->list();
    }

    /**
     * @param  list<Line>  $lines
     * @return list<Priced>
     */
    public function price(array $lines): array
    {
        return $this->stock->price($lines);
    }

    /** @param  list<Priced>  $lines */
    public function begin(string $key, string $channel, string $branchId, ?string $studentId, string $method, array $lines): string
    {
        return $this->pos->begin($key, $channel, $branchId, $studentId, $method, $lines);
    }

    /** @return array{0: string, 1: Sale|null} */
    public function previous(?string $key, string $channel): array
    {
        return $this->pos->previous($key, $channel);
    }

    public function restock(string $saleId): void
    {
        $this->pos->restock($saleId);
    }

    /**
     * The sale row a canteen void locks: branch, student, total, time and whether it was voided; null when it is not a sale
     * of `$channel`.
     *
     * @return array{branchId: string, studentId: string|null, totalMinor: int, at: string, voided: bool}|null
     */
    public function lockSale(string $saleId, string $channel): ?array
    {
        return $this->pos->lockSale($saleId, $channel);
    }
}
