<?php

declare(strict_types=1);

/* Port of LibraryIT (AT-12.x): loans by barcode, a borrowing limit, and a late return fined through an invoice. */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('fines a late return through an invoice', function (): void {
    $a = AddonSchool::make('ad-lib', 1202, CapturingOtpSender::install(), 'library');
    $this->putJson('/api/v1/addons/library/settings', ['finePerDay' => ['amountMinor' => 200, 'currency' => 'USD'], 'maxLoans' => 1], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-amount');
    expect($this->putJson('/api/v1/addons/library/settings', ['finePerDay' => ['amountMinor' => 200, 'currency' => 'EGP'], 'maxLoans' => 1], $a->owner)->assertOk()->json('maxLoans'))
        ->toBe(1);
    $item = $this->postJson('/api/v1/addons/library/items', [
        'title' => 'رحلة إلى المريخ', 'authors' => ['هدى علي'], 'language' => 'ar', 'copies' => [['barcode' => 'L-1'], ['barcode' => 'L-2']],
    ], $a->owner)->assertCreated();
    expect(array_column($item->json('copies'), 'status'))->toBe(['AVAILABLE', 'AVAILABLE']);
    $this->postJson('/api/v1/addons/library/items', ['title' => 'كتاب', 'copies' => [['barcode' => 'L-1']]], $a->owner)->assertStatus(409)->assertJsonPath('code', 'barcode-used');
    $this->postJson('/api/v1/addons/library/items', ['title' => 'كتاب', 'copies' => [['barcode' => 'X'], ['barcode' => 'X']]], $a->owner)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-barcode');
    expect($this->getJson('/api/v1/addons/library/items?q='.urlencode('المريخ'), $a->parent)->assertOk()->json('items'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/addons/library/items?q=l-2', $a->parent)->assertOk()->json('items'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/addons/library/items?q=nothing', $a->parent)->assertOk()->json('items'))->toBe([]);

    $lend = fn (string $barcode, string $who) => $this->postJson('/api/v1/addons/library/loans', [
        'itemCopyBarcode' => $barcode, 'borrowerId' => $who, 'dueOn' => $a->today->addDays(7)->toDateString(),
    ], $a->owner);
    $loan = $lend('L-1', $a->pupil)->assertCreated()->json('id');
    $lend('L-1', $a->other)->assertStatus(409)->assertJsonPath('code', 'copy-not-available');
    $lend('L-2', $a->pupil)->assertStatus(422)->assertJsonPath('code', 'too-many-loans');
    $lend('L-2', (string) Str::uuid())->assertNotFound();
    $this->postJson('/api/v1/addons/library/loans', [], $a->parent)->assertForbidden();
    expect($this->getJson("/api/v1/addons/library/loans?borrowerId={$a->other}", $a->parent)->assertOk()->json())->toBe([])
        ->and($this->getJson('/api/v1/addons/library/loans', $a->parent)->assertOk()->json('*.id'))->toBe([$loan]);
    $this->postJson('/api/v1/addons/library/copies/L-1/status', ['status' => 'LOST'], $a->owner)->assertStatus(409)->assertJsonPath('code', 'copy-on-loan');

    // Three days late.
    DB::table('addon_library_loan')->where('id', $loan)->update(['loaned_on' => $a->today->subDays(10)->toDateString(), 'due_on' => $a->today->subDays(3)->toDateString()]);
    $overdue = $this->getJson('/api/v1/addons/library/loans?overdue=true', $a->owner)->assertOk()->json();
    expect($overdue)->toHaveCount(1)->and($overdue[0]['overdueDays'])->toBe(3)->and($overdue[0]['borrowerName']['ar'])->toBe('ليلى أحمد');
    $back = $this->postJson("/api/v1/addons/library/loans/{$loan}/return", [], $a->owner)->assertOk();
    expect($back->json('fine.amountMinor'))->toBe(600);
    $this->postJson("/api/v1/addons/library/loans/{$loan}/return", [], $a->owner)->assertOk()->assertJsonPath('fine.amountMinor', 600); // repeated: no second fine
    $invoices = FeeSchool::invoicesOf($a->parent, $a->pupil);
    expect($invoices)->toHaveCount(1)->and($invoices[0]['balance']['amountMinor'])->toBe(600)->and($invoices[0]['id'])->toBe($back->json('invoiceId'));
    $lend('L-1', $a->other)->assertCreated();
    expect($this->postJson('/api/v1/addons/library/copies/L-2/status', ['status' => 'DAMAGED'], $a->owner)->assertOk()->json('copies.1.status'))->toBe('DAMAGED');
});
