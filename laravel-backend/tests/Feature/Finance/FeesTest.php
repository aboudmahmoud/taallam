<?php

declare(strict_types=1);

/**
 * Ports CashierDayIT's assignment, sibling discount and ledger-scope parts (the payments come with P06-T03) and the
 * fee, discount and invoice rules of FeeService and Billing.
 */

use App\Modules\Finance\Support\NumberSequences;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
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

it('assigns fees to a class with an automatic sibling discount and keeps the ledger in scope', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-day', '+201000004201', $this->otp);
    $auth = $f->s->auth;
    $students = [];
    foreach ([['سارة', '2017-01-10'], ['سليم', '2018-03-02'], ['نور', '2018-04-04']] as [$name, $birth]) {
        $id = People::createStudent($f->s, $name, $birth);
        People::enroll($f->s, $id, 'G1-A', $today->subDays(30)->toDateString());
        $students[] = $id;
    }
    [$elder, $younger, $loner] = $students;
    $f->guardian($elder, '+201042010001', 'والد سارة وسليم');
    $f->guardian($younger, '+201042010001', 'والد سارة وسليم');
    $rule = $this->postJson('/api/v1/discount-rules', [
        'kind' => 'SIBLING', 'name' => ['ar' => 'خصم الأخوة'], 'valueType' => 'PERCENT', 'value' => 10, 'conditions' => ['siblingOrderFrom' => 2],
        'feeItemIds' => [$f->tuitionItem], 'requiresApproval' => false,
    ], $auth)->assertCreated();
    expect($rule->json('value'))->toBe(10)->and($rule->json('conditions'))->toBe(['siblingOrderFrom' => 2]);

    $result = $f->assign(classIds: [$f->s->classes['G1-A']]);
    expect($result)->toEqual(['assigned' => 3, 'skipped' => 0, 'invoices' => 9]);
    // Assigning again skips everyone (idempotent per student).
    expect($f->assign(studentIds: [$elder])['skipped'])->toBe(1);

    $elderInvoices = FeeSchool::invoicesOf($auth, $elder);
    expect(array_map(static fn (array $i): int => $i['total']['amountMinor'], $elderInvoices))->toBe([1_260_000, 945_000, 945_000])
        ->and(array_map(static fn (array $i): string => $i['status'], $elderInvoices))->toBe(['OVERDUE', 'OPEN', 'OPEN'])
        ->and($elderInvoices[0]['lines'])->toHaveCount(2)
        ->and($elderInvoices[0]['lines'][0]['description'])->toBe(['ar' => 'مصروفات دراسية', 'en' => 'Tuition'])
        ->and($elderInvoices[0]['lines'][0]['amount']['amountMinor'])->toBe(1_200_000);
    foreach ($elderInvoices as $i) {
        expect($i['number'])->toMatch('/^INV-\d{4}-\d{6}$/');
    }
    $younger_ = FeeSchool::invoicesOf($auth, $younger);
    expect(array_sum(array_map(static fn (array $i): int => $i['balance']['amountMinor'], $younger_)))->toBe(3_150_000 - 300_000)
        ->and(array_map(static fn (array $i): int => $i['lines'][0]['discount']['amountMinor'], $younger_))->toBe([120_000, 90_000, 90_000]);
    $grants = $this->getJson('/api/v1/discount-grants', $auth)->assertOk()->json();
    expect($grants)->toHaveCount(1)->and($grants[0]['status'])->toBe('APPROVED')->and($grants[0]['studentId'])->toBe($younger)
        ->and($grants[0]['amount'])->toBe(FeeSchool::money(300_000));

    // Ledger: three invoices and the discount, with a running balance.
    $ledger = $this->getJson("/api/v1/students/{$younger}/ledger", $auth)->assertOk();
    expect($ledger->json('balance.amountMinor'))->toBe(2_850_000)
        ->and($ledger->json('overdue.amountMinor'))->toBe(1_260_000 - 120_000)
        ->and($ledger->json('nextDue'))->toBe(['dueOn' => $f->dueDates[1]->toDateString(), 'amount' => FeeSchool::money(945_000 - 90_000)])
        ->and(array_column($ledger->json('entries'), 'kind'))->toBe(['INVOICE', 'INVOICE', 'INVOICE', 'DISCOUNT', 'DISCOUNT', 'DISCOUNT']);

    // The guardian sees their children only.
    $parent = ['Authorization' => 'Bearer '.Provisioning::otpToken($f->tenantId, 'fin-day', '+201042010001', $this->otp)];
    $this->getJson("/api/v1/students/{$younger}/ledger", $parent)->assertOk();
    $this->getJson("/api/v1/students/{$loner}/ledger", $parent)->assertNotFound();
    $this->getJson("/api/v1/invoices?studentId={$loner}", $parent)->assertNotFound();
    $mine = $this->getJson('/api/v1/invoices?limit=200', $parent)->assertOk()->json('items');
    expect(collect($mine)->pluck('studentId')->unique()->sort()->values()->all())->toBe(collect([$elder, $younger])->sort()->values()->all());

    // Keyset pages over all invoices.
    $page = $this->getJson('/api/v1/invoices?limit=4', $auth)->assertOk();
    expect($page->json('items'))->toHaveCount(4)->and($page->json('nextCursor'))->toBeString();
    $rest = $this->getJson('/api/v1/invoices?limit=50&cursor='.$page->json('nextCursor'), $auth)->assertOk();
    expect($rest->json('items'))->toHaveCount(5)->and($rest->json('nextCursor'))->toBeNull();
    $this->getJson('/api/v1/invoices?cursor=nope', $auth)->assertStatus(422)->assertJsonPath('code', 'invalid-cursor');
});

it('validates structures, needs a second person for discounts and bills ad-hoc invoices', function (): void {
    $today = AttendanceClass::today();
    $f = FeeSchool::setup('fin-rules', '+201000004203', $this->otp);
    $auth = $f->s->auth;
    $student = People::createStudent($f->s, 'ليلى');
    People::enroll($f->s, $student, 'G1-A', $today->subDays(30)->toDateString());

    $this->postJson('/api/v1/fee-items', ['code' => 'TUI', 'name' => ['ar' => 'مكرر'], 'kind' => 'TUITION'], $auth)->assertStatus(409)->assertJsonPath('code', 'duplicate-code');
    expect(array_column($this->getJson('/api/v1/fee-items', $auth)->assertOk()->json(), 'code'))->toBe(['BOOKS', 'TUI']);
    $plan = static fn (array $shares): array => ['name' => ['ar' => 'خطة'], 'installments' => array_map(
        static fn (int|float $pct, int $n): array => ['dueOn' => $today->addDays($n * 30)->toDateString(), 'sharePct' => $pct], $shares, array_keys($shares),
    )];
    $structure = static fn (array $plans): array => [
        'academicYearId' => $f->s->yearId, 'gradeNodeId' => $f->s->grades['G1'], 'name' => ['ar' => 'هيكل'], 'currency' => 'EGP',
        'lines' => [['feeItemId' => $f->tuitionItem, 'amount' => FeeSchool::money(100_000)]], 'installmentPlans' => $plans,
    ];
    $this->postJson('/api/v1/fee-structures', $structure([$plan([50, 40])]), $auth)->assertStatus(422)->assertJsonPath('code', 'shares-must-total-100');
    $this->postJson('/api/v1/fee-structures', $structure([]), $auth)->assertStatus(422)->assertJsonPath('code', 'plan-required');
    $thirds = $this->postJson('/api/v1/fee-structures', $structure([$plan([33.33, 33.33, 33.34])]), $auth)->assertCreated();
    expect($thirds->json('installmentPlans.0.installments.*.sharePct'))->toBe([33.33, 33.33, 33.34])
        ->and($thirds->json('installmentPlans.0.isDefault'))->toBeTrue()
        ->and($thirds->json('total'))->toBe(FeeSchool::money(100_000));
    expect($this->getJson("/api/v1/fee-structures?academicYearId={$f->s->yearId}", $auth)->assertOk()->json())->toHaveCount(2);

    // A manual discount needs a justification and a reviewer other than the requester.
    $manual = $this->postJson('/api/v1/discount-rules', [
        'kind' => 'MANUAL', 'name' => ['ar' => 'خصم خاص'], 'valueType' => 'FIXED', 'value' => '250.00',
    ], $auth)->assertCreated()->json('id');
    $f->assign(studentIds: [$student]);
    $this->postJson('/api/v1/discount-grants', ['studentId' => $student, 'ruleId' => $manual], $auth)->assertStatus(422)->assertJsonPath('code', 'justification-required');
    $grant = $this->postJson('/api/v1/discount-grants', ['studentId' => $student, 'ruleId' => $manual, 'justification' => 'ظروف خاصة'], $auth)->assertCreated();
    expect($grant->json('status'))->toBe('PENDING')->and($grant->json('amount'))->toBe(FeeSchool::money(25_000));
    $this->postJson('/api/v1/discount-grants', ['studentId' => $student, 'ruleId' => $manual, 'justification' => 'مرة أخرى'], $auth)
        ->assertStatus(409)->assertJsonPath('code', 'grant-exists');
    $review = '/api/v1/discount-grants/'.$grant->json('id').'/review';
    $this->postJson($review, ['decision' => 'APPROVE'], $auth)->assertStatus(422)->assertJsonPath('code', 'self-approval');
    $manager = $f->manager('+201042030009', $this->otp);
    expect($this->getJson('/api/v1/discount-grants?status=PENDING', $manager)->assertOk()->json('*.id'))->toBe([$grant->json('id')]);
    $this->postJson($review, ['decision' => 'APPROVE'], $manager)->assertOk()->assertJsonPath('status', 'APPROVED');
    $this->postJson($review, ['decision' => 'APPROVE'], $manager)->assertStatus(409)->assertJsonPath('code', 'already-reviewed');
    $invoices = FeeSchool::invoicesOf($auth, $student);
    // 250.00 spread over the three installments by what each can absorb (12,600 / 9,450 / 9,450 → 10,000 / 7,500 / 7,500).
    expect(array_map(static fn (array $i): int => $i['total']['amountMinor'] - $i['balance']['amountMinor'], $invoices))->toBe([10_000, 7_500, 7_500]);

    // Ad-hoc invoice: one currency, known items, description defaults to the item name; numbers keep counting.
    $adHoc = $this->postJson('/api/v1/invoices', [
        'studentId' => $student, 'dueOn' => $today->addDays(5)->toDateString(), 'lines' => [['feeItemId' => $f->booksItem, 'amount' => FeeSchool::money(7_500)]],
    ], $auth)->assertCreated();
    expect($adHoc->json('lines.0.description'))->toBe(['ar' => 'كتب', 'en' => 'Books'])->and($adHoc->json('status'))->toBe('OPEN')
        ->and($adHoc->json('number'))->toBe(sprintf('INV-%d-%06d', $today->year, 4));
    $this->postJson('/api/v1/invoices', [
        'studentId' => $student, 'dueOn' => $today->toDateString(),
        'lines' => [['feeItemId' => $f->booksItem, 'amount' => FeeSchool::money(1)], ['feeItemId' => $f->tuitionItem, 'amount' => ['amountMinor' => 1, 'currency' => 'USD']]],
    ], $auth)->assertStatus(422)->assertJsonPath('code', 'currency-mismatch');
    $this->postJson('/api/v1/invoices', ['studentId' => $student, 'dueOn' => $today->toDateString(), 'lines' => [['feeItemId' => $f->booksItem, 'amount' => FeeSchool::money(0)]]], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'invalid-amount');

    // Settings: defaults, then stored; the late fee must be in the school's currency.
    expect($this->getJson('/api/v1/finance/settings', $auth)->assertOk()->json())
        ->toBe(['lateFee' => FeeSchool::money(0), 'lateFeeGraceDays' => 7, 'reminderDaysBefore' => 3, 'receiptFooter' => null]);
    $this->putJson('/api/v1/finance/settings', ['lateFee' => FeeSchool::money(5_000), 'lateFeeGraceDays' => 3, 'reminderDaysBefore' => 2, 'receiptFooter' => '  شكراً  '], $auth)
        ->assertOk()->assertJsonPath('receiptFooter', 'شكراً');
    $this->putJson('/api/v1/finance/settings', ['lateFee' => ['amountMinor' => 1, 'currency' => 'USD'], 'lateFeeGraceDays' => 3, 'reminderDaysBefore' => 2], $auth)
        ->assertStatus(422)->assertJsonPath('code', 'currency-mismatch');
    expect($this->getJson('/api/v1/finance/settings', $auth)->json('lateFeeGraceDays'))->toBe(3);
});

it('keeps number sequences gap-free when a transaction rolls back', function (): void {
    $f = FeeSchool::setup('fin-seq', '+201000004204', $this->otp);
    $sequences = resolve(NumberSequences::class);
    $system = static fn (Closure $work): mixed => resolve(SystemAccess::class)->asSystem($f->tenantId, 'test', static fn (): mixed => TenantDB::transaction($work));
    expect($system(fn (): int => $sequences->next('TEST')))->toBe(1)
        ->and($system(fn (): int => $sequences->next('TEST')))->toBe(2);
    expect(fn (): mixed => $system(function () use ($sequences): never {
        $sequences->next('TEST');
        throw new RuntimeException('rollback');
    }))->toThrow(RuntimeException::class);
    expect($system(fn (): int => $sequences->next('TEST')))->toBe(3)
        ->and($system(fn (): array => $sequences->reserve('TEST', 5)))->toBe([4, 8])
        ->and($system(fn (): int => $sequences->next('OTHER')))->toBe(1);
});
