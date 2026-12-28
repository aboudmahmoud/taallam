<?php

declare(strict_types=1);

/* Port of CanteenIT (AT-12.x): the wallet is credited by a paid invoice, and balance, daily limit, allergies and family blocks stop a purchase. */

use App\Platform\Outbox\OutboxRelay;
use Illuminate\Support\Str;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps a prepaid wallet with limits and allergies', function (): void {
    $a = AddonSchool::make('ad-canteen', 1205, CapturingOtpSender::install(), 'canteen', 'inventory');
    $product = fn (string $sku, int $price, array $allergens = []): string => (string) $this->postJson('/api/v1/addons/inventory/products', [
        'sku' => $sku, 'name' => ['ar' => $sku], 'category' => 'FOOD', 'price' => FeeSchool::money($price), 'allergens' => $allergens,
    ], $a->owner)->assertCreated()->json('id');
    $juice = $product('JUICE', 1_000);
    $peanuts = $product('PEANUT-BAR', 1_500, ['فول سوداني']);
    $chips = $product('CHIPS', 500);
    foreach ([$juice, $peanuts, $chips] as $p) {
        $this->postJson('/api/v1/addons/inventory/stock-movements', ['productId' => $p, 'kind' => 'RECEIPT', 'quantity' => 50], $a->owner)->assertCreated();
    }
    expect($this->getJson('/api/v1/addons/canteen/products', $a->parent)->assertOk()->json())->toHaveCount(3);
    $this->putJson("/api/v1/students/{$a->pupil}/medical", ['allergies' => 'Peanuts'], $a->owner)->assertOk();
    $qr = (string) $this->getJson("/api/v1/students/{$a->pupil}/id-card", $a->owner)->assertOk()->json('qrPayload');
    $wallet = "/api/v1/addons/canteen/wallets/{$a->pupil}";
    $buy = fn (string $product, int $qty = 1, ?string $key = null) => $this->postJson('/api/v1/addons/canteen/purchases', [
        'studentQr' => $qr, 'lines' => [['productId' => $product, 'quantity' => $qty]],
    ], $a->owner + ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    $balance = fn (): int => $this->getJson($wallet, $a->parent)->assertOk()->json('balance.amountMinor');
    $drain = static function (): void {
        while (resolve(OutboxRelay::class)->relayOnce() > 0);
    };

    $buy($juice)->assertStatus(422)->assertJsonPath('code', 'insufficient-balance');
    $this->getJson("/api/v1/addons/canteen/wallets/{$a->other}", $a->parent)->assertNotFound();
    expect($this->postJson('/api/v1/addons/canteen/card', ['studentQr' => $qr], $a->owner)->assertOk()->json('allergies'))->toBe(['Peanuts']);

    // Asked twice: the second replaces the first. Nothing is credited until the invoice is paid.
    $this->postJson("{$wallet}/top-ups", ['amount' => FeeSchool::money(9_000)], $a->parent)->assertCreated();
    $topUp = $this->postJson("{$wallet}/top-ups", ['amount' => FeeSchool::money(5_000)], $a->parent)->assertCreated();
    expect($balance())->toBe(0)
        ->and(array_values(array_filter(FeeSchool::invoicesOf($a->parent, $a->pupil), static fn (array $i): bool => $i['status'] !== 'VOID')))->toHaveCount(1)
        ->and($this->getJson($wallet, $a->parent)->json('pendingInvoiceId'))->toBe($topUp->json('invoiceId'));
    $this->postJson('/api/v1/cashier-shifts', ['branchId' => $a->s->branchId, 'openingFloat' => FeeSchool::money(0)], $a->owner)->assertCreated();
    $paid = $this->postJson('/api/v1/payments', [
        'studentId' => $a->pupil, 'method' => 'CASH', 'amount' => FeeSchool::money(5_000), 'allocations' => [['invoiceId' => $topUp->json('invoiceId'), 'amount' => FeeSchool::money(5_000)]],
    ], $a->owner + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $drain();
    expect($balance())->toBe(5_000);

    $buy($peanuts)->assertStatus(422)->assertJsonPath('code', 'allergy-block');
    $this->patchJson($wallet, ['dailyLimit' => FeeSchool::money(2_500), 'blockedProductIds' => [$chips]], $a->parent + ['Content-Type' => 'application/merge-patch+json'])->assertOk();
    $buy($chips)->assertStatus(422)->assertJsonPath('code', 'product-blocked');
    $key = (string) Str::uuid();
    $bought = $buy($juice, 2, $key)->assertCreated();
    expect($bought->json('balance.amountMinor'))->toBe(3_000)
        ->and($buy($juice, 2, $key)->assertCreated()->json('saleId'))->toBe($bought->json('saleId'));
    $buy($juice)->assertStatus(422)->assertJsonPath('code', 'daily-limit');
    expect($balance())->toBe(3_000);
    $view = $this->getJson($wallet, $a->parent)->assertOk();
    expect($view->json('recent.0.items.0'))->toBe('JUICE ×2')->and($view->json('allergies'))->toBe(['Peanuts'])->and($view->json('spentToday.amountMinor'))->toBe(2_000);

    $this->postJson("/api/v1/addons/canteen/purchases/{$bought->json('saleId')}/void", ['reason' => 'خطأ'], $a->owner)->assertOk();
    expect($balance())->toBe(5_000);

    // The limit comes off with null; the second purchase finds the money spent.
    $this->patchJson($wallet, ['dailyLimit' => null], $a->parent + ['Content-Type' => 'application/merge-patch+json'])->assertOk()->assertJsonPath('dailyLimit', null);
    $buy($juice, 3)->assertCreated();
    $buy($juice, 3)->assertStatus(422)->assertJsonPath('code', 'insufficient-balance');
    expect($balance())->toBe(2_000)
        ->and((string) json_encode(AddonSchool::inbox($a->parent), JSON_UNESCAPED_UNICODE))->toContain('20.00 EGP');

    // Cash at the canteen is credited at once, and the same request twice counts once.
    $dk = (string) Str::uuid();
    foreach ([1, 2] as $_) {
        $this->postJson("{$wallet}/deposits", ['amount' => FeeSchool::money(1_000), 'method' => 'CASH'], $a->owner + ['Idempotency-Key' => $dk])->assertCreated();
    }
    expect($balance())->toBe(3_000);

    // The top-up payment is taken back by a second person: so is the credit.
    [, $manager] = $a->staffWith('+201012050008', 'مدير الفرع', 'branch-manager');
    $r = $this->postJson("/api/v1/payments/{$paid->json('id')}/reversals", ['kind' => 'REFUND', 'amount' => FeeSchool::money(5_000), 'reason' => 'رد المبلغ'],
        $a->owner + ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $this->postJson("/api/v1/payment-reversals/{$r->json('id')}/review", ['decision' => 'APPROVE'], $manager)->assertOk();
    $drain();
    expect($balance())->toBe(-2_000);
});
