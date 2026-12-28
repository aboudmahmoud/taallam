<?php

declare(strict_types=1);

namespace App\Modules\Addons\Inventory;

use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Http\Problems\FeatureDisabledProblem;
use App\Platform\Imports\ImportChecks;
use App\Platform\Imports\ImportColumn;
use App\Platform\Imports\ImportCommitted;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRow;
use App\Platform\Imports\ImportRowOutcome;
use App\Platform\Imports\ImportSession;
use App\Platform\Money\CurrencyCode;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\Contracts\FeatureFlags;
use App\Platform\Tenancy\TenantDB;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;

/** Import entity PRODUCTS (Kotlin `ProductImport`): new products with their opening stock, or an update of a product with the same SKU (stock unchanged). */
final readonly class ProductImport implements ImportHandler
{
    public function __construct(private StockService $stock, private TenantClock $clock, private FeatureFlags $flags) {}

    public function entity(): string
    {
        return 'PRODUCTS';
    }

    public function columns(): array
    {
        return [
            ImportColumn::of('sku', 'كود الصنف', 'SKU', true, 'UNI-M-12'),
            ImportColumn::of('name_ar', 'الاسم بالعربية', 'Arabic name', true, 'زي مدرسي مقاس 12'),
            ImportColumn::of('name_en', 'الاسم بالإنجليزية', 'English name', example: 'Uniform size 12'),
            ImportColumn::of('category', 'النوع', 'Category', example: 'UNIFORM'),
            ImportColumn::of('price', 'السعر', 'Price', true, '350.00'),
            ImportColumn::of('barcode', 'الباركود', 'Barcode', example: '6221000000000'),
            ImportColumn::of('stock', 'الرصيد الافتتاحي', 'Opening stock', example: '40'),
            ImportColumn::of('reorder_level', 'حد إعادة الطلب', 'Reorder level', example: '10'),
            ImportColumn::of('allergens', 'مسببات الحساسية', 'Allergens', example: 'حليب، مكسرات'),
        ];
    }

    public function open(array $options): ImportSession
    {
        if (! $this->flags->isEnabled('inventory')) {
            throw new FeatureDisabledProblem('inventory');
        }
        Authz::require('addons:inventory:manage');
        $currency = $this->clock->currency();

        return new class($this->stock, $currency, self::digits($currency)) implements ImportSession
        {
            /** @var array<string, true> */
            private array $seen = [];

            public function __construct(private readonly StockService $stock, private readonly string $currency, private readonly int $digits) {}

            public function validate(ImportRow $row): array
            {
                $errors = ImportChecks::required($row, ['sku', 'name_ar', 'price']);
                if (($sku = $row->get('sku')) !== null) {
                    if (isset($this->seen[$sku])) {
                        $errors[] = new ImportError('sku', 'duplicate', "Code {$sku} is in the file twice");
                    }
                    $this->seen[$sku] = true;
                }
                if (($price = $row->get('price')) !== null && $this->minor($price) === null) {
                    $errors[] = new ImportError('price', 'invalid', 'The price is not a valid amount');
                }
                if (($c = $row->get('category')) !== null && ! in_array($c, StockService::CATEGORIES, true)) {
                    $errors[] = new ImportError('category', 'invalid', "Unknown category {$c}");
                }
                foreach (['stock', 'reorder_level'] as $col) {
                    if (($v = $row->get($col)) !== null && (ImportChecks::parseInt($v) ?? -1) < 0) {
                        $errors[] = new ImportError($col, 'invalid', 'Enter a whole number, zero or more');
                    }
                }

                return $errors;
            }

            public function commit(ImportRow $row): ImportCommitted
            {
                $old = $this->stock->bySku((string) $row->get('sku'));
                $allergens = $row->get('allergens');

                return TenantDB::transaction(function () use ($row, $old, $allergens): ImportCommitted {
                    $saved = $this->stock->save($old['id'] ?? null, [
                        'sku' => (string) $row->get('sku'), 'barcode' => $row->get('barcode'), 'name' => ['ar' => (string) $row->get('name_ar'), 'en' => $row->get('name_en')],
                        'category' => $row->get('category'), 'price' => ['amountMinor' => (int) $this->minor((string) $row->get('price')), 'currency' => $this->currency],
                        'reorderLevel' => ImportChecks::parseInt($row->get('reorder_level')),
                        'allergens' => $allergens === null ? [] : (preg_split('/[،,]/u', $allergens) ?: []),
                    ]);
                    $opening = ImportChecks::parseInt($row->get('stock')) ?? 0;
                    if ($old === null && $opening > 0) {
                        $this->stock->change($saved['id'], 'RECEIPT', $opening, 'Opening stock', null);
                    }

                    return new ImportCommitted($old === null ? ImportRowOutcome::Created : ImportRowOutcome::Updated, $saved['id']);
                });
            }

            private function minor(string $text): ?int
            {
                try {
                    $v = BigDecimal::of(trim(ImportChecks::latinDigits($text)))->withPointMovedRight($this->digits)->toBigInteger()->toInt();
                    // toBigInteger() above throws when a fraction remains: more decimals than the currency has.
                } catch (MathException) {
                    return null;
                }

                return $v >= 0 ? $v : null;
            }
        };
    }

    private static function digits(string $currency): int
    {
        return CurrencyCode::of($currency)->minorDigits();
    }
}
