<?php

declare(strict_types=1);

/**
 * Ports CashierDayIT "expenses and payroll need a second person" (minus the expenses report, which comes with P06-T08)
 * and the exchange-rate rules of BackOfficeService.
 */
use App\Modules\Finance\BackOffice\BackOfficeService;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Money\CurrencyCode;
use App\Platform\Money\Money;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Finance\FeeSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->otp = CapturingOtpSender::install();
});

it('needs a second person for expenses and payroll', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-office', '+201000004202', $this->otp);
    $auth = $f->s->auth;
    $teacher = AttendanceClass::staff($f->s, 'أ. هالة', '+201042020001', true);
    $this->postJson("/api/v1/staff/{$teacher}/contracts", [
        'kind' => 'FULL_TIME', 'startsOn' => $today->subMonths(3)->toDateString(), 'payBasis' => 'MIXED', 'monthlySalary' => FeeSchool::money(900_000),
        'perSessionRate' => FeeSchool::money(5_000),
    ], $auth)->assertCreated();
    $manager = $f->manager('+201042020009', $this->otp);

    $category = $this->postJson('/api/v1/expense-categories', ['name' => ['ar' => 'صيانة']], $auth)->assertCreated()->json('id');
    expect($this->getJson('/api/v1/expense-categories', $auth)->assertOk()->json())->toBe([['id' => $category, 'name' => ['ar' => 'صيانة', 'en' => null]]]);
    $expense = $this->postJson('/api/v1/expenses', [
        'branchId' => $f->s->branchId, 'categoryId' => $category, 'amount' => FeeSchool::money(120_000), 'spentOn' => $today->toDateString(), 'description' => ' إصلاح تكييف ',
    ], $auth)->assertCreated();
    expect($expense->json('status'))->toBe('PENDING')->and($expense->json('description'))->toBe('إصلاح تكييف');
    $this->postJson('/api/v1/expenses', [
        'branchId' => $f->s->branchId, 'categoryId' => $category, 'amount' => FeeSchool::money(1), 'spentOn' => $today->addDay()->toDateString(),
    ], $auth)->assertStatus(422)->assertJsonPath('code', 'spent-in-future');
    $review = '/api/v1/expenses/'.$expense->json('id').'/review';
    $this->postJson($review, ['decision' => 'APPROVE'], $auth)->assertStatus(422)->assertJsonPath('code', 'self-approval');
    $this->postJson($review, ['decision' => 'APPROVE'], $manager)->assertOk()->assertJsonPath('status', 'APPROVED');
    $this->postJson($review, ['decision' => 'APPROVE'], $manager)->assertStatus(409)->assertJsonPath('code', 'already-reviewed');
    expect($this->getJson('/api/v1/expenses?from='.$today->toDateString().'&to='.$today->toDateString(), $auth)->assertOk()->json('*.status'))->toBe(['APPROVED']);

    $period = $today->format('Y-m');
    $run = $this->postJson('/api/v1/payroll-runs', ['period' => $period, 'branchId' => $f->s->branchId], $auth)->assertCreated();
    $lines = $run->json('lines');
    expect($lines)->toHaveCount(1)->and($lines[0]['staffId'])->toBe($teacher)->and($lines[0]['base']['amountMinor'])->toBe(900_000)
        ->and($lines[0]['net']['amountMinor'])->toBe(900_000)->and($run->json('status'))->toBe('DRAFT')->and($run->json('total.amountMinor'))->toBe(900_000);
    $this->postJson('/api/v1/payroll-runs', ['period' => $period, 'branchId' => $f->s->branchId], $auth)->assertStatus(409)->assertJsonPath('code', 'payroll-exists');
    $this->postJson('/api/v1/payroll-runs', ['period' => '2026-13'], $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-period');
    $flow = '/api/v1/payroll-runs/'.$run->json('id').'/workflow';
    $this->postJson($flow, ['action' => 'POST'], $manager)->assertStatus(409)->assertJsonPath('code', 'invalid-transition');
    $this->postJson($flow, ['action' => 'APPROVE'], $auth)->assertStatus(422)->assertJsonPath('code', 'self-approval');
    $this->postJson($flow, ['action' => 'APPROVE'], $manager)->assertOk()->assertJsonPath('status', 'APPROVED');
    $this->postJson($flow, ['action' => 'POST'], $manager)->assertOk()->assertJsonPath('status', 'POSTED');
    expect($this->getJson('/api/v1/payroll-runs', $auth)->assertOk()->json('*.status'))->toBe(['POSTED']);

    $this->postJson('/api/v1/exchange-rates', ['base' => 'usd', 'quote' => 'EGP', 'rate' => '48.25', 'validFrom' => $today->toDateString()], $auth)
        ->assertCreated()->assertNoContent(201);
    expect($this->getJson('/api/v1/exchange-rates', $auth)->assertOk()->json())->toBe([['base' => 'USD', 'quote' => 'EGP', 'rate' => '48.25000000', 'validFrom' => $today->toDateString()]]);
    $this->postJson('/api/v1/exchange-rates', ['base' => 'USD', 'quote' => 'EGP', 'rate' => '1', 'validFrom' => $today->toDateString()], $auth)
        ->assertStatus(409)->assertJsonPath('code', 'rate-exists');
    $this->postJson('/api/v1/exchange-rates', ['base' => 'USD', 'quote' => 'USD', 'rate' => '1', 'validFrom' => $today->toDateString()], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'same-currency');
    $this->postJson('/api/v1/exchange-rates', ['base' => 'EUR', 'quote' => 'EGP', 'rate' => '1.123456789', 'validFrom' => $today->toDateString()], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-rate');

    // Conversion uses the rate in force, half-even to the quote's minor unit.
    $this->actingInTenant($f->tenantId);
    $egp = resolve(BackOfficeService::class)->convert(new Money(1_001, new CurrencyCode('USD')), 'EGP', $today);
    expect($egp->amountMinor)->toBe(48_298)->and(fn () => resolve(BackOfficeService::class)->convert(new Money(1, new CurrencyCode('USD')), 'EGP', $today->subDay()))
        ->toThrow(DomainProblem::class);
});
