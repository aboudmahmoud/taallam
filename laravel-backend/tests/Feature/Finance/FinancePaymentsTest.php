<?php

declare(strict_types=1);

/**
 * Ports CashierDayIT's collection part (AT-4.2): a shift, cash and card collection with gap-free receipts and
 * idempotent retries, a four-eyes refund, closing with counted denominations and the variance, the ledger, the guardian's
 * receipt notification, offline receipt blocks and the payment rules. Reports, receipt files and the daily run come with
 * P06-T08.
 */

use App\Platform\Outbox\OutboxRelay;
use Illuminate\Support\Str;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('runs a cashier day from collection to reconciliation', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-day', '+201000004201', $this->otp);
    $auth = $f->s->auth;
    $elder = People::createStudent($f->s, 'سارة', '2017-01-10');
    $loner = People::createStudent($f->s, 'نور', '2018-04-04');
    foreach ([$elder, $loner] as $id) {
        People::enroll($f->s, $id, 'G1-A', $today->subDays(30)->toDateString());
    }
    $f->guardian($elder, '+201042010001', 'والد سارة');
    $f->assign(studentIds: [$elder, $loner]);
    $elderInvoices = FeeSchool::invoicesOf($auth, $elder);
    $pay = fn (array $body, ?string $key = null) => $this->postJson('/api/v1/payments', $body, [...$auth, 'Idempotency-Key' => $key ?? (string) Str::uuid()]);

    // Cash needs an open shift; 500.00 float; one open shift per cashier and branch.
    $pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(1_000)])->assertStatus(422)->assertJsonPath('code', 'shift-required');
    $shift = $this->postJson('/api/v1/cashier-shifts', ['branchId' => $f->s->branchId, 'openingFloat' => FeeSchool::money(50_000)], $auth)->assertCreated();
    $shiftId = $shift->json('id');
    $this->postJson('/api/v1/cashier-shifts', ['branchId' => $f->s->branchId, 'openingFloat' => FeeSchool::money(0)], $auth)
        ->assertStatus(409)->assertJsonPath('code', 'shift-already-open');

    // Cash 10,000.00 → oldest installment first (partial); retried with the same key → the same payment.
    $cashKey = (string) Str::uuid();
    $cash = $pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(1_000_000)], $cashKey)->assertCreated();
    expect($cash->json('status'))->toBe('POSTED')->and($cash->json('shiftId'))->toBe($shiftId)
        ->and($cash->json('allocations'))->toBe([['invoiceId' => $elderInvoices[0]['id'], 'amount' => FeeSchool::money(1_000_000)]]);
    $receipt = '/^R-[A-Za-z0-9-]+-'.$today->year.'-(\d{6})$/';
    expect($cash->json('receiptNumber'))->toMatch($receipt)->and(substr($cash->json('receiptNumber'), -6))->toBe('000001');
    expect($pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(1_000_000)], $cashKey)->assertCreated()->json('id'))->toBe($cash->json('id'));

    // Card 5,000.00 with its POS reference, split explicitly over two invoices.
    $card = $pay([
        'studentId' => $elder, 'method' => 'CARD', 'amount' => FeeSchool::money(500_000), 'reference' => 'POS-7781',
        'allocations' => [
            ['invoiceId' => $elderInvoices[0]['id'], 'amount' => FeeSchool::money(260_000)],
            ['invoiceId' => $elderInvoices[1]['id'], 'amount' => FeeSchool::money(240_000)],
        ],
    ])->assertCreated();
    expect(substr($card->json('receiptNumber'), -6))->toBe('000002');
    $pay(['studentId' => $elder, 'method' => 'CARD', 'amount' => FeeSchool::money(1_000)])->assertStatus(422)->assertJsonPath('code', 'reference-required');
    $pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(99_000_000)])->assertStatus(422)->assertJsonPath('code', 'overpayment')
        ->assertJsonPath('outstanding.amountMinor', 3_150_000 - 1_500_000);
    $pay(['studentId' => $elder, 'method' => 'CARD', 'amount' => FeeSchool::money(1_000), 'reference' => 'x',
        'allocations' => [['invoiceId' => $elderInvoices[2]['id'], 'amount' => FeeSchool::money(999)]]])->assertStatus(422)->assertJsonPath('code', 'allocation-mismatch');
    $pay(['studentId' => $elder, 'method' => 'ONLINE', 'amount' => FeeSchool::money(1_000)])->assertStatus(422)->assertJsonPath('code', 'invalid-method');
    $this->postJson('/api/v1/payments', ['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(1_000)], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'idempotency-key-required');
    expect(FeeSchool::invoicesOf($auth, $elder)[0]['status'])->toBe('PAID');

    // Refund 2,000.00 of the cash payment: requested by the cashier, approved by the branch manager only.
    $manager = $f->manager('+201042010009', $this->otp);
    $reversal = $this->postJson('/api/v1/payments/'.$cash->json('id').'/reversals', ['kind' => 'REFUND', 'amount' => FeeSchool::money(200_000), 'reason' => 'رد جزء من المبلغ'],
        [...$auth, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $this->postJson('/api/v1/payments/'.$cash->json('id').'/reversals', ['kind' => 'REFUND', 'amount' => FeeSchool::money(1), 'reason' => 'مرة أخرى للتجربة'], $auth)
        ->assertStatus(409)->assertJsonPath('code', 'reversal-pending');
    $review = '/api/v1/payment-reversals/'.$reversal->json('id').'/review';
    expect($this->getJson('/api/v1/payment-reversals?status=REQUESTED', $manager)->assertOk()->json('*.id'))->toBe([$reversal->json('id')]);
    $this->postJson($review, ['decision' => 'APPROVE'], $auth)->assertStatus(422)->assertJsonPath('code', 'self-approval');
    $this->postJson($review, ['decision' => 'APPROVE'], $manager)->assertOk()->assertJsonPath('status', 'POSTED');
    expect($this->getJson('/api/v1/payment-reversals?status=REQUESTED', $manager)->assertOk()->json())->toBe([]);
    $cashNow = collect($this->getJson("/api/v1/payments?studentId={$elder}", $auth)->assertOk()->json('items'))->firstWhere('id', $cash->json('id'));
    expect($cashNow['status'])->toBe('PARTIALLY_REFUNDED')->and($cashNow['allocations'][0]['amount']['amountMinor'])->toBe(800_000);
    expect(FeeSchool::invoicesOf($auth, $elder)[0]['status'])->toBe('OVERDUE');

    // Offline receipts: a block reserved for the shift; a number outside it or used twice is refused.
    $block = $this->postJson('/api/v1/receipt-blocks', ['shiftId' => $shiftId, 'deviceId' => 'tablet-1', 'size' => 3], $auth)->assertCreated()->json();
    expect($block['from'])->toBe(1)->and($block['to'])->toBe(3)->and($block['prefix'])->toEndWith("-{$today->year}-");
    $offline = $pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(10_000), 'offlineReceiptNumber' => $block['prefix'].'2'])->assertCreated();
    expect($offline->json('receiptNumber'))->toBe($block['prefix'].'2')->and($offline->json('offlineReceiptNumber'))->toBe($block['prefix'].'2');
    $pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(10_000), 'offlineReceiptNumber' => $block['prefix'].'2'])
        ->assertStatus(409)->assertJsonPath('code', 'receipt-number-used');
    $pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(10_000), 'offlineReceiptNumber' => $block['prefix'].'9'])
        ->assertStatus(422)->assertJsonPath('code', 'receipt-number-not-reserved');

    // Close: expected = 500 + 10,000 + 100 − 2,000 = 8,600.00; counted 8 × 1,000 + 5 × 100 = 8,500.00 → short 100.00.
    $closed = $this->postJson("/api/v1/cashier-shifts/{$shiftId}/close", [
        'denominations' => [['valueMinor' => 100_000, 'count' => 8], ['valueMinor' => 10_000, 'count' => 5]], 'note' => 'عجز بسيط',
    ], $auth)->assertOk();
    expect($closed->json('expectedCash.amountMinor'))->toBe(860_000)->and($closed->json('countedCash.amountMinor'))->toBe(850_000)
        ->and($closed->json('variance.amountMinor'))->toBe(-10_000)->and($closed->json('totalsByMethod.CARD.amountMinor'))->toBe(500_000)
        ->and($closed->json('totalsByMethod.CASH.amountMinor'))->toBe(810_000)->and($closed->json('status'))->toBe('CLOSED');
    $this->postJson("/api/v1/cashier-shifts/{$shiftId}/close", ['denominations' => []], $auth)->assertStatus(409)->assertJsonPath('code', 'shift-closed');
    $pay(['studentId' => $elder, 'method' => 'CASH', 'amount' => FeeSchool::money(1_000)])->assertStatus(422)->assertJsonPath('code', 'shift-required');
    expect($this->getJson('/api/v1/cashier-shifts', $auth)->assertOk()->json('*.id'))->toBe([$shiftId]);

    // Ledger: 31,500 billed − 15,100 paid + 2,000 refunded = 18,400.00, with a running balance per entry.
    $ledger = $this->getJson("/api/v1/students/{$elder}/ledger", $auth)->assertOk();
    $entries = $ledger->json('entries');
    expect($ledger->json('balance.amountMinor'))->toBe(1_840_000)->and($entries[count($entries) - 1]['runningBalance']['amountMinor'])->toBe(1_840_000)
        ->and(array_values(array_unique(array_column($entries, 'kind'))))->toBe(['INVOICE', 'PAYMENT', 'REVERSAL']);

    // The guardian sees their child only; payment receipts reached their inbox.
    $parent = ['Authorization' => 'Bearer '.Provisioning::otpToken($f->tenantId, 'fin-day', '+201042010001', $this->otp)];
    expect(collect($this->getJson('/api/v1/payments', $parent)->assertOk()->json('items'))->pluck('studentId')->unique()->all())->toBe([$elder]);
    $this->getJson("/api/v1/payments?studentId={$loner}", $parent)->assertNotFound();
    while (resolve(OutboxRelay::class)->relayOnce() > 0) {
        // deliver finance.payment-posted
    }
    $inbox = collect($this->getJson('/api/v1/notifications', $parent)->assertOk()->json('items'))->pluck('eventKey');
    expect($inbox->filter(fn (string $k): bool => $k === 'finance.receipt-issued'))->toHaveCount(3);
    $this->postJson('/api/v1/receipts/'.$cash->json('receiptId').'/send', [], $auth)->assertStatus(202)->assertJsonPath('queued', 1);
});

it('keeps receipt numbers gap-free when payments fail and pages payments newest first', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-gap', '+201000004301', $this->otp);
    $auth = $f->s->auth;
    $students = [];
    foreach (range(1, 3) as $i) {
        $students[] = $id = People::createStudent($f->s, "طالب {$i}");
        People::enroll($f->s, $id, 'G1-A', $today->subDays(30)->toDateString());
    }
    $f->assign(studentIds: $students);
    $ok = [];
    foreach (range(0, 21) as $i) {
        // Every 11th request overpays and must fail without consuming a number.
        $amount = $i % 11 === 10 ? 900_000_000 : 1_000;
        $res = $this->postJson('/api/v1/payments', ['studentId' => $students[$i % 3], 'method' => 'TRANSFER', 'amount' => FeeSchool::money($amount), 'reference' => "TRX-{$i}"],
            [...$auth, 'Idempotency-Key' => (string) Str::uuid()]);
        if ($res->status() === 201) {
            $ok[] = (int) substr((string) $res->json('receiptNumber'), -6);
        } else {
            $res->assertStatus(422)->assertJsonPath('code', 'overpayment');
        }
    }
    expect($ok)->toBe(range(1, 20));
    $page = $this->getJson('/api/v1/payments?limit=15', $auth)->assertOk();
    expect($page->json('items'))->toHaveCount(15)->and($page->json('nextCursor'))->toBeString();
    $rest = $this->getJson('/api/v1/payments?limit=15&cursor='.$page->json('nextCursor'), $auth)->assertOk();
    expect($rest->json('items'))->toHaveCount(5)->and($rest->json('nextCursor'))->toBeNull();
    $ids = [...$page->json('items.*.id'), ...$rest->json('items.*.id')];
    $sorted = $ids;
    rsort($sorted);
    expect($ids)->toBe($sorted);
});
