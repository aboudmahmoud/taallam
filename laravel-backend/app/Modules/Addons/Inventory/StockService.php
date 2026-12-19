<?php

declare(strict_types=1);

namespace App\Modules\Addons\Inventory;

use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

/**
 * Products and stock (Kotlin `StockService`). Every change of stock is a movement; stock never goes below zero, whoever sells
 * at the same time.
 *
 * @phpstan-type Product array{id: string, sku: string, barcode: string|null, name: array<string, string|null>, category: string, price: array{amountMinor: int, currency: string},
 *     stock: int, reorderLevel: int, allergens: list<string>}
 * @phpstan-type ProductInput array{sku: string, barcode: string|null, name: array{ar: string, en: string|null}, category: string|null, price: array{amountMinor: int, currency: string},
 *     reorderLevel: int|null, allergens: list<string>}
 * @phpstan-type Line array{productId: string, quantity: int, unitPrice: array{amountMinor: int, currency: string}|null}
 * @phpstan-type Priced array{product: Product, quantity: int, total: int}
 */
final readonly class StockService
{
    public const array CATEGORIES = ['BOOK', 'UNIFORM', 'STATIONERY', 'FOOD', 'OTHER'];

    public function __construct(private TenantClock $clock, private TenantContext $context, private AuditTrail $audit) {}

    /** @return list<Product> */
    public function list(): array
    {
        return $this->read(null);
    }

    /** @return Product */
    public function get(string $id): array
    {
        return $this->read($id)[0] ?? throw new NotFoundProblem('Product', $id);
    }

    /** @return Product|null */
    public function bySku(string $sku): ?array
    {
        $row = TenantDB::table('addon_inventory_product')->whereNull('deleted_at')->where('sku', trim($sku))->value('id');

        return $row === null ? null : $this->get((string) $row);
    }

    /**
     * @param  ProductInput  $b
     * @return Product
     */
    public function save(?string $id, array $b): array
    {
        $sku = trim($b['sku']);
        if ($sku === '' || mb_strlen($sku) > 60) {
            throw new DomainProblem('sku-required', 'Enter the product code');
        }
        $currency = $this->clock->currency();
        if ($b['price']['amountMinor'] < 0 || $b['price']['currency'] !== $currency) {
            throw new DomainProblem('invalid-amount', "The price is zero or more in {$currency}");
        }
        $category = $b['category'] ?? 'OTHER';
        if (! in_array($category, self::CATEGORIES, true)) {
            throw new DomainProblem('invalid-category', "Unknown category {$category}");
        }
        if (($b['reorderLevel'] ?? 0) < 0) {
            throw new DomainProblem('invalid-reorder-level', 'The reorder level is zero or more');
        }
        $allergens = array_values(array_unique(array_filter(array_map(trim(...), $b['allergens']), static fn (string $a): bool => $a !== '')));
        $barcode = $b['barcode'] === null || trim($b['barcode']) === '' ? null : trim($b['barcode']);
        $pid = $id ?? (string) Str::uuid7();
        $now = Instant::toDb($this->clock->now());
        $values = [
            'sku' => $sku, 'barcode' => $barcode, 'name' => json_encode($b['name'], JSON_UNESCAPED_UNICODE), 'category' => $category, 'price_minor' => $b['price']['amountMinor'],
            'reorder_level' => $b['reorderLevel'] ?? 0, 'allergens' => json_encode($allergens, JSON_UNESCAPED_UNICODE), 'updated_at' => $now,
        ];
        TenantDB::transaction(function () use ($id, $pid, $values, $now, $currency, $sku, $b): void {
            try {
                if ($id === null) {
                    TenantDB::insert('addon_inventory_product', ['id' => $pid, ...$values, 'currency' => $currency, 'created_at' => $now, 'created_by' => $this->context->require()->userId]);
                } else {
                    $this->get($id);
                    TenantDB::table('addon_inventory_product')->where('id', $id)->update($values);
                }
            } catch (UniqueConstraintViolationException) {
                throw new ConflictProblem('product-exists', 'Another product has this code or barcode');
            }
            $this->audit->record($id === null ? 'inventory.product.create' : 'inventory.product.update', 'Product', $pid, after: ['sku' => $sku, 'price' => $b['price']['amountMinor']]);
        });

        return $this->get($pid);
    }

    public function delete(string $id): void
    {
        $this->get($id);
        TenantDB::transaction(function () use ($id): void {
            TenantDB::table('addon_inventory_product')->where('id', $id)->update(['deleted_at' => Instant::toDb($this->clock->now())]);
            $this->audit->record('inventory.product.delete', 'Product', $id);
        });
    }

    /**
     * RECEIPT and RETURN add; ADJUSTMENT corrects a count in either direction and needs a note.
     *
     * @return Product
     */
    public function move(string $productId, string $kind, int $quantity, ?string $note): array
    {
        match ($kind) {
            'RECEIPT', 'RETURN' => $quantity > 0 ?: throw new DomainProblem('invalid-quantity', 'The quantity must be positive'),
            'ADJUSTMENT' => $quantity !== 0 ? (trim((string) $note) !== '' ?: throw new DomainProblem('note-required', 'Say why the count changed'))
                : throw new DomainProblem('invalid-quantity', 'The quantity cannot be zero'),
            default => throw new DomainProblem('invalid-kind', "Unknown movement {$kind}"),
        };
        $this->get($productId);
        TenantDB::transaction(function () use ($productId, $kind, $quantity, $note): void {
            $this->change($productId, $kind, $quantity, $note, null);
            $this->audit->record('inventory.stock.'.strtolower($kind), 'Product', $productId, after: ['quantity' => $quantity, 'note' => $note]);
        });

        return $this->get($productId);
    }

    /** Changes the stock by `$quantity` with a movement; refuses to go below zero. Runs inside the caller's transaction. */
    public function change(string $productId, string $kind, int $quantity, ?string $note, ?string $saleId): void
    {
        $now = Instant::toDb($this->clock->now());
        $changed = TenantDB::table('addon_inventory_product')->where('id', $productId)->whereRaw('stock + ? >= 0', [$quantity])
            ->increment('stock', $quantity, ['updated_at' => $now]);
        if ($changed === 0) {
            throw new DomainProblem('out-of-stock', 'Not enough in stock', ['productId' => $productId]);
        }
        TenantDB::insert('addon_inventory_stock_movement', [
            'id' => (string) Str::uuid7(), 'product_id' => $productId, 'kind' => $kind, 'quantity' => $quantity, 'note' => $note === null ? null : mb_substr(trim($note), 0, 300),
            'sale_id' => $saleId, 'at' => $now, 'by_user' => $this->context->require()->requireUser(),
        ]);
    }

    /**
     * Products of a sale at today's price; when the till showed another price, the sale stops so nobody pays a price they did
     * not see.
     *
     * @param  list<Line>  $lines
     * @return list<Priced>
     */
    public function price(array $lines): array
    {
        if ($lines === [] || count($lines) > 100) {
            throw new DomainProblem('lines-required', 'A sale has 1 to 100 lines');
        }
        if (array_any($lines, static fn (array $l): bool => $l['quantity'] < 1 || $l['quantity'] > 1000)) {
            throw new DomainProblem('invalid-quantity', 'Quantities are 1 to 1000');
        }
        $byProduct = [];
        foreach ($lines as $l) {
            $byProduct[$l['productId']][] = $l;
        }
        $out = [];
        foreach ($byProduct as $id => $group) {
            $p = $this->get((string) $id);
            if (array_any($group, static fn (array $l): bool => $l['unitPrice'] !== null && $l['unitPrice'] !== $p['price'])) {
                throw new DomainProblem('price-changed', 'The price has changed', ['productId' => (string) $id, 'price' => $p['price']]);
            }
            $quantity = array_sum(array_column($group, 'quantity'));
            $out[] = ['product' => $p, 'quantity' => $quantity, 'total' => $p['price']['amountMinor'] * $quantity];
        }

        return $out;
    }

    /** @return list<Product> */
    private function read(?string $id): array
    {
        return array_values(array_map(static function (stdClass $r): array {
            $allergens = json_decode((string) $r->allergens, true);

            return [
                'id' => (string) $r->id, 'sku' => (string) $r->sku, 'barcode' => $r->barcode === null ? null : (string) $r->barcode, 'name' => (array) json_decode((string) $r->name, true),
                'category' => (string) $r->category, 'price' => ['amountMinor' => (int) $r->price_minor, 'currency' => trim((string) $r->currency)], 'stock' => (int) $r->stock,
                'reorderLevel' => (int) $r->reorder_level, 'allergens' => is_array($allergens) ? array_values(array_map(strval(...), $allergens)) : [],
            ];
        }, TenantDB::table('addon_inventory_product')->whereNull('deleted_at')->when($id !== null, static fn ($q) => $q->where('id', $id))->orderBy('sku')->get()->all()));
    }
}
