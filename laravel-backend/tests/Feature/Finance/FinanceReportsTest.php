<?php

declare(strict_types=1);

/**
 * Ports the rest of CashierDayIT (AT-4.2) and FinanceJobsIT: the finance reports in JSON, XLSX and PDF, printed receipts
 * (A4 PDF and the 80 mm PNG) and the daily run (overdue notice once, the late fee after the grace period, the reminder
 * before an installment is due).
 */

use App\Modules\Documents\Engine\PdfEngine;
use Illuminate\Support\Str;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Academic\People;
use Tests\Support\Documents\FakePdfEngine;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('reports collections, outstanding and aging, and prints receipts', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-rep', '+201000004301', $this->otp);
    $auth = $f->s->auth;
    $student = People::createStudent($f->s, 'سارة', '2017-01-10');
    People::enroll($f->s, $student, 'G1-A', $today->subDays(30)->toDateString());
    $f->assign(studentIds: [$student]);
    $this->postJson('/api/v1/cashier-shifts', ['branchId' => $f->s->branchId, 'openingFloat' => FeeSchool::money(50_000)], $auth)->assertCreated();
    $cash = $this->postJson('/api/v1/payments', ['studentId' => $student, 'method' => 'CASH', 'amount' => FeeSchool::money(1_000_000)],
        [...$auth, 'Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $collections = $this->getJson('/api/v1/finance/reports/daily-collections', $auth)->assertOk();
    expect($collections->json('currency'))->toBe('EGP')
        ->and($collections->json('rows'))->toHaveCount(1)
        ->and($collections->json('rows.0'))->toMatchArray(['key' => $today->toDateString(), 'count' => 1, 'gross' => 1_000_000, 'refunded' => 0, 'net' => 1_000_000, 'CASH' => 1_000_000, 'CARD' => 0])
        ->and($collections->json('totals'))->toMatchArray(['key' => 'الإجمالي', 'gross' => 1_000_000])
        ->and(collect($collections->json('columns'))->firstWhere('key', 'gross'))->toBe(['key' => 'gross', 'label' => ['ar' => 'إجمالي التحصيل', 'en' => 'Collected'], 'type' => 'MONEY']);

    // 3,150.00 billed in 40/30/30 installments; 10,000.00 paid on the first (due ten days ago).
    $outstanding = $this->getJson('/api/v1/finance/reports/outstanding', $auth)->assertOk();
    expect($outstanding->json('rows'))->toHaveCount(1)
        ->and($outstanding->json('rows.0'))->toMatchArray(['invoices' => 3, 'balance' => 3_150_000 - 1_000_000, 'overdue' => 260_000, 'oldestDue' => $f->dueDates[0]->toDateString()])
        ->and($outstanding->json('rows.0.key'))->toContain('سارة');
    $aging = $this->getJson('/api/v1/finance/reports/aging', $auth)->assertOk();
    expect($aging->json('rows.0'))->toMatchArray(['current' => 1_890_000, 'd1_30' => 260_000, 'd31_60' => 0, 'total' => 2_150_000]);
    $revenue = $this->getJson('/api/v1/finance/reports/revenue-by-fee-type', $auth)->assertOk();
    expect(collect($revenue->json('rows'))->pluck('billed', 'kind')->all())->toBe(['TUITION' => 3_000_000, 'BOOKS' => 150_000]);
    $this->getJson('/api/v1/finance/reports/cashier-reconciliation', $auth)->assertOk()->assertJsonPath('rows.0.expected', 1_050_000)->assertJsonPath('rows.0.status', 'OPEN');

    $this->getJson('/api/v1/finance/reports/nope', $auth)->assertStatus(422)->assertJsonPath('code', 'unknown-report');
    $this->getJson('/api/v1/finance/reports/aging?from=2026-05-02&to=2026-05-01', $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-range');
    $this->getJson('/api/v1/finance/reports/aging?format=CSV', $auth)->assertStatus(422)->assertJsonPath('code', 'unsupported-format');

    $xlsx = $this->get('/api/v1/finance/reports/daily-collections?format=XLSX', $auth)->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertHeader('Content-Disposition', 'attachment; filename="daily-collections.xlsx"');
    expect(substr((string) $xlsx->getContent(), 0, 2))->toBe('PK');

    // Without a PDF engine, printing answers renderer-unavailable; the fake engine shows what is printed.
    app()->offsetUnset(PdfEngine::class);
    $receipt = '/api/v1/receipts/'.$cash->json('receiptId');
    $this->get($receipt, $auth)->assertStatus(422)->assertJsonPath('code', 'renderer-unavailable');
    $fake = FakePdfEngine::install();
    $a4 = $this->get($receipt, $auth)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr((string) $a4->getContent(), 0, 5))->toBe('%PDF-')
        ->and($fake->last())->toContain($cash->json('receiptNumber'))->toContain('10000.00 EGP')->toContain('نقدي')->toContain('إيصال استلام نقدية');
    $roll = $this->get($receipt.'?layout=THERMAL_80MM', $auth)->assertOk()->assertHeader('Content-Type', 'image/png');
    expect((string) $roll->getContent())->toStartWith("\x89PNG\r\n\x1a\n576x");
    $this->get($receipt.'?layout=A5', $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-layout');
    $this->get('/api/v1/receipts/'.Str::uuid(), $auth)->assertNotFound();
    $this->get('/api/v1/finance/reports/aging?format=PDF', $auth)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($fake->last())->toContain('A4 landscape')->toContain('21500.00')->toContain('أكثر من 90 يوم');
});

it('marks overdue invoices, adds the late fee once and reminds before the due date', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-job', '+201000004302', $this->otp);
    $auth = $f->s->auth;
    $student = People::createStudent($f->s, 'نور', '2017-02-02');
    People::enroll($f->s, $student, 'G1-A', $today->subDays(30)->toDateString());
    $f->guardian($student, '+201043020001');
    $this->putJson('/api/v1/finance/settings', ['lateFee' => FeeSchool::money(2_500), 'lateFeeGraceDays' => 7, 'reminderDaysBefore' => 3], $auth)->assertOk();
    $f->assign(studentIds: [$student]);

    $this->artisan('finance:daily')->assertSuccessful();
    $this->artisan('finance:daily')->assertSuccessful();

    $invoices = FeeSchool::invoicesOf($auth, $student);
    $late = array_values(array_filter($invoices, static fn (array $i): bool => str_starts_with((string) $i['lines'][0]['description']['en'], 'Late fee')));
    expect($invoices)->toHaveCount(4)
        ->and($late)->toHaveCount(1)
        ->and($late[0]['total'])->toBe(FeeSchool::money(2_500))
        ->and($late[0]['lines'][0]['description']['ar'])->toContain('غرامة تأخير')
        ->and($late[0]['dueOn'])->toBe($today->addDays(7)->toDateString());
    $first = collect($invoices)->firstWhere('dueOn', $f->dueDates[0]->toDateString());
    expect($first['status'])->toBe('OVERDUE');

    $parent = ['Authorization' => 'Bearer '.Provisioning::otpToken($f->tenantId, 'fin-job', '+201043020001', $this->otp)];
    $keys = collect($this->getJson('/api/v1/notifications', $parent)->assertOk()->json('items'))->pluck('eventKey')->sort()->values()->all();
    expect($keys)->toBe(['finance.installment-due', 'finance.invoice-overdue']);
});
