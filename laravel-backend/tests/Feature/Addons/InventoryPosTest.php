<?php

declare(strict_types=1);

/* Port of InventoryPosIT (AT-12.x): stock never goes negative, a sale is a receipt in the cashier's shift or an invoice. */

use Illuminate\Support\Str;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('moves stock and money together', function (): void {
    $a = AddonSchool::make('ad-pos', 1203, CapturingOtpSender::install(), 'inventory');
    $uniform = $this->postJson('/api/v1/addons/inventory/products', [
        'sku' => 'UNI-12', 'name' => ['ar' => 'زي مقاس 12', 'en' => 'Uniform 12'], 'category' => 'UNIFORM', 'price' => ['amountMinor' => 35_000, 'currency' => 'EGP'],
    ], $a->owner)->assertCreated()->json('id');
    $this->postJson('/api/v1/addons/inventory/products', ['sku' => 'UNI-12', 'name' => ['ar' => 'x'], 'price' => ['amountMinor' => 1, 'currency' => 'EGP']], $a->owner)
        ->assertStatus(409)->assertJsonPath('code', 'product-exists');
    $this->postJson('/api/v1/addons/inventory/stock-movements', ['productId' => $uniform, 'kind' => 'ADJUSTMENT', 'quantity' => 5], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'note-required');
    $this->postJson('/api/v1/addons/inventory/stock-movements', ['productId' => $uniform, 'kind' => 'RECEIPT', 'quantity' => 5], $a->owner)->assertCreated()->assertJsonPath('stock', 5);
    $this->postJson('/api/v1/addons/inventory/stock-movements', ['productId' => $uniform, 'kind' => 'ADJUSTMENT', 'quantity' => -9, 'note' => 'جرد'], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'out-of-stock');

    $sale = fn (int $qty, array $extra = [], ?string $key = null) => $this->postJson('/api/v1/addons/pos/sales', [
        'lines' => [['productId' => $uniform, 'quantity' => $qty]], 'method' => 'CASH', ...$extra,
    ], $a->owner + ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    $stock = fn (): int => $this->getJson('/api/v1/addons/inventory/products', $a->owner)->assertOk()->json('0.stock');

    $sale(1)->assertStatus(422)->assertJsonPath('code', 'shift-required');
    expect($stock())->toBe(5);
    $shift = $this->postJson('/api/v1/cashier-shifts', ['branchId' => $a->s->branchId, 'openingFloat' => FeeSchool::money(0)], $a->owner)->assertCreated()->json('id');
    $key = (string) Str::uuid();
    $sold = $sale(2, ['studentId' => $a->pupil], $key)->assertCreated();
    expect($sold->json('receiptNumber'))->toMatch('/^S-.+-'.$a->today->year.'-000001$/')
        ->and($sale(2, ['studentId' => $a->pupil], $key)->assertCreated()->json('id'))->toBe($sold->json('id'))
        ->and($stock())->toBe(3);
    $sale(4)->assertStatus(422)->assertJsonPath('code', 'out-of-stock');
    $sale(1, ['lines' => [['productId' => $uniform, 'quantity' => 1, 'unitPrice' => FeeSchool::money(1)]]])->assertStatus(422)->assertJsonPath('code', 'price-changed');
    $this->postJson('/api/v1/addons/pos/sales', ['lines' => [['productId' => $uniform, 'quantity' => 1]], 'method' => 'CASH'], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'idempotency-key-required');

    // Two tills sell the last pieces: only one gets them (the second finds the stock gone).
    $sale(2)->assertCreated();
    $sale(2)->assertStatus(422)->assertJsonPath('code', 'out-of-stock');
    expect($stock())->toBe(1);

    // On account: an invoice for the family instead of cash.
    $onAccount = $sale(1, ['studentId' => $a->pupil, 'chargeToLedger' => true])->assertCreated();
    expect(FeeSchool::invoicesOf($a->parent, $a->pupil)[0]['balance']['amountMinor'])->toBe(35_000)->and($stock())->toBe(0);
    $this->postJson("/api/v1/addons/pos/sales/{$onAccount->json('id')}/void", ['reason' => 'خطأ'], $a->owner)->assertOk()->assertJsonPath('voided', true);
    expect($stock())->toBe(1);
    $this->postJson("/api/v1/addons/pos/sales/{$onAccount->json('id')}/void", ['reason' => 'خطأ'], $a->owner)->assertStatus(409)->assertJsonPath('code', 'already-voided');

    // Voiding the first sale gives back the goods and the cash: 2 sales of 2 → 1 left in the drawer.
    $this->postJson("/api/v1/addons/pos/sales/{$sold->json('id')}/void", ['reason' => 'مقاس خطأ'], $a->owner)->assertOk();
    expect($stock())->toBe(3)
        ->and($this->getJson('/api/v1/addons/pos/sales', $a->owner)->assertOk()->json())->toHaveCount(3);
    $report = $this->getJson("/api/v1/finance/reports/daily-collections?from={$a->today->toDateString()}&to={$a->today->toDateString()}", $a->owner)->assertOk();
    expect($report->json('totals.gross'))->toBe(70_000);
    $closed = $this->postJson("/api/v1/cashier-shifts/{$shift}/close", ['denominations' => [['valueMinor' => 10_000, 'count' => 7]]], $a->owner)->assertOk();
    expect($closed->json('expectedCash.amountMinor'))->toBe(70_000)->and($closed->json('variance.amountMinor'))->toBe(0);
    $this->getJson('/api/v1/addons/pos/sales', $a->parent)->assertForbidden();
});

it('imports the library catalogue and the products', function (): void {
    $a = AddonSchool::make('ad-import', 1212, CapturingOtpSender::install(), 'library', 'inventory');
    $run = function (string $entity, string $csv) use ($a): array {
        $t = test();
        $bytes = "\u{FEFF}".$csv;
        $ticket = $t->postJson('/api/v1/files', ['fileName' => 'data.csv', 'mime' => 'text/csv', 'size' => strlen($bytes), 'purpose' => 'IMPORT'], $a->owner)->assertCreated();
        $t->call('PUT', $ticket->json('uploadUrl'), [], [], [], $t->transformHeadersToServerVars($a->owner + ['Content-Type' => 'text/csv']), $bytes)->assertOk();
        $id = (string) $t->postJson('/api/v1/imports', ['entity' => $entity, 'fileId' => $ticket->json('fileId'), 'dryRun' => false], $a->owner)->assertStatus(202)->json('id');
        expect($t->getJson("/api/v1/jobs/{$id}", $a->owner)->assertOk()->json('status'))->toBe('SUCCEEDED');

        return $t->getJson("/api/v1/imports/{$id}/report", $a->owner)->assertOk()->json();
    };
    $books = $run('LIBRARY_ITEMS', "title,authors,isbn,language,barcode\nعلوم,منى,978977,ar,B-1\nعلوم,منى,978977,ar,B-2\nتاريخ,,,ar,B-3\n");
    expect($books['committed'])->toBe(3);
    $items = collect($this->getJson('/api/v1/addons/library/items', $a->owner)->assertOk()->json('items'))->mapWithKeys(fn (array $i): array => [$i['title'] => count($i['copies'])])->all();
    expect($items)->toEqualCanonicalizing(['علوم' => 2, 'تاريخ' => 1]);
    $goods = $run('PRODUCTS', "sku,name_ar,name_en,category,price,barcode,stock,reorder_level,allergens\nP1,عصير,Juice,FOOD,12.50,,30,5,\n");
    expect($goods['committed'])->toBe(1);
    $p = $this->getJson('/api/v1/addons/inventory/products', $a->owner)->assertOk()->json();
    expect($p)->toHaveCount(1)->and([$p[0]['price']['amountMinor'], $p[0]['stock']])->toBe([1250, 30]);

    // Switched off, neither the add-on nor its import is there.
    AddonSchool::flags($a->tenantId, ['inventory' => false]);
    $this->getJson('/api/v1/addons/inventory/products', $a->owner)->assertNotFound();
});
