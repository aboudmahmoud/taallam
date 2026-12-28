<?php

declare(strict_types=1);

namespace App\Modules\Finance\Payments;

use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Events\InvoicePaid;
use App\Modules\Finance\Events\PaymentPosted;
use App\Modules\Finance\Events\PaymentReversed;
use App\Modules\Finance\Models\CashierShift;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentAllocation;
use App\Modules\Finance\Models\PaymentReversal;
use App\Modules\Finance\Models\Receipt;
use App\Modules\Finance\Models\ReceiptBlock;
use App\Modules\Finance\Support\CounterSaleTotals;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Finance\Support\Ledger;
use App\Modules\Finance\Support\NumberSequences;
use App\Modules\Tenancy\Api\BranchInfo;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Outbox\OutboxWriter;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/**
 * Collection, receipts, cashier shifts and reversals (Kotlin `PaymentService`, M20, R20.1–R20.6).
 *
 * @phpstan-type MoneyInput array{amountMinor: int, currency: string}
 * @phpstan-type PaymentInput array{studentId: string, method: string, amount: MoneyInput, payerGuardianId: string|null, shiftId: string|null, reference: string|null, allocations: list<array{invoiceId: string, amount: MoneyInput}>|null, offlineReceiptNumber: string|null, collectedAt: CarbonImmutable|null}
 * @phpstan-type Plan list<array{0: Invoice, 1: int}>
 */
final readonly class PaymentService
{
    public const array METHODS = ['CASH', 'TRANSFER', 'CARD', 'WALLET', 'ONLINE', 'CHEQUE', 'KIOSK'];

    public const array SETTLED = ['POSTED', 'PARTIALLY_REFUNDED', 'REVERSED'];

    public const array REVERSAL_KINDS = ['VOID', 'REFUND'];

    public const array REVERSAL_STATUSES = ['REQUESTED', 'APPROVED', 'REJECTED', 'POSTED'];

    public function __construct(
        private NumberSequences $sequences,
        private Ledger $ledger,
        private FinanceAccess $access,
        private FinanceCalendar $calendar,
        private TenancyApi $tenancy,
        private OutboxWriter $outbox,
        private AuditTrail $audit,
        private TenantContext $context,
        private CounterSaleTotals $counter,
    ) {}

    // ---- collection ----

    /**
     * Records a payment at the counter and posts it with a receipt (R20.1). Retries carrying the same Idempotency-Key return
     * the first result; amounts go to the given invoices or, when omitted, to the oldest due first (R20.2).
     *
     * @param  PaymentInput  $b
     * @return array<string, mixed>
     */
    public function record(array $b, ?string $idempotencyKey): array
    {
        $key = $idempotencyKey === null ? '' : trim($idempotencyKey);
        if ($key === '') {
            throw new DomainProblem('idempotency-key-required', 'Send an Idempotency-Key header');
        }

        return TenantDB::transaction(function () use ($b, $key): array {
            $existing = Payment::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if ($existing->student_id !== $b['studentId'] || $existing->amount_minor !== $b['amount']['amountMinor']) {
                    throw new ConflictProblem('idempotency-key-reused', 'This Idempotency-Key was used for another payment');
                }

                return $this->dto($existing);
            }
            $method = $b['method'];
            if ($method === 'ONLINE' || $method === 'KIOSK') {
                throw new DomainProblem('invalid-method', 'Online payments start at /payments/online');
            }
            if ($b['amount']['amountMinor'] <= 0) {
                throw new DomainProblem('invalid-amount', 'The amount must be positive');
            }
            if (in_array($method, ['TRANSFER', 'CHEQUE', 'CARD'], true) && trim($b['reference'] ?? '') === '') {
                throw new DomainProblem('reference-required', "A {$method} payment needs its reference");
            }
            $branch = $this->access->requireStudent($b['studentId']);
            $user = $this->context->require()->requireUser();
            $now = $this->calendar->now();
            $collectedAt = $b['collectedAt'] ?? $now;
            if ($collectedAt->gt($now->addSeconds(300))) {
                throw new DomainProblem('collected-in-future', 'collectedAt is in the future');
            }
            $shift = $this->resolveShift($b['shiftId'], $branch, $user, $method === 'CASH' || $b['offlineReceiptNumber'] !== null);
            $open = Invoice::query()->where('student_id', $b['studentId'])->whereIn('status', Billing::UNPAID)->oldest('due_on')->oldest()->lockForUpdate()->get()->all();
            $plan = $this->planAllocations($b, array_values($open));
            $payment = Payment::query()->create([
                'student_id' => $b['studentId'], 'branch_id' => $branch, 'method' => $method, 'amount_minor' => $b['amount']['amountMinor'], 'currency' => $b['amount']['currency'],
                'collected_at' => $collectedAt, 'idempotency_key' => $key, 'status' => 'PENDING', 'refunded_minor' => 0, 'payer_guardian_id' => $b['payerGuardianId'],
                'shift_id' => $shift?->id, 'cashier_id' => $user, 'reference' => $b['reference'] === null ? null : trim($b['reference']),
                'invoice_ids' => array_map(static fn (array $p): string => $p[0]->id, $plan),
            ]);
            $this->post($payment, $plan, $b['offlineReceiptNumber'], $shift);
            $this->audit->record('finance.payment.record', 'Payment', $payment->id, after: ['amount' => $payment->amount_minor, 'method' => $payment->method]);

            return $this->dto($payment);
        });
    }

    private function resolveShift(?string $shiftId, string $branch, string $user, bool $required): ?CashierShift
    {
        $shift = $shiftId !== null
            ? (CashierShift::query()->whereKey($shiftId)->where('cashier_id', $user)->first() ?? throw new NotFoundProblem('CashierShift', $shiftId))
            : $this->openShift($user, $branch);
        if ($shift === null) {
            if ($required) {
                throw new DomainProblem('shift-required', 'Open a cashier shift before collecting cash');
            }

            return null;
        }
        if ($shift->status !== 'OPEN') {
            throw new DomainProblem('shift-closed', 'The cashier shift is closed');
        }
        if ($shift->branch_id !== $branch) {
            throw new DomainProblem('shift-branch-mismatch', 'The shift belongs to another branch');
        }

        return $shift;
    }

    private function openShift(string $user, string $branch): ?CashierShift
    {
        return CashierShift::query()->where('cashier_id', $user)->where('branch_id', $branch)->where('status', 'OPEN')->first();
    }

    /**
     * @param  PaymentInput  $b
     * @param  list<Invoice>  $open
     * @return Plan
     */
    private function planAllocations(array $b, array $open): array
    {
        $currency = $b['amount']['currency'];
        $wrong = array_find($open, static fn (Invoice $i): bool => $i->currency !== $currency);
        if ($wrong !== null && ! array_any($open, static fn (Invoice $i): bool => $i->currency === $currency)) {
            throw new DomainProblem('currency-mismatch', "Invoices are in {$wrong->currency}");
        }
        $candidates = array_values(array_filter($open, static fn (Invoice $i): bool => $i->currency === $currency && Billing::balance($i) > 0));
        $amount = $b['amount']['amountMinor'];
        if (($b['allocations'] ?? []) === []) {
            $outstanding = array_sum(array_map(Billing::balance(...), $candidates));
            if ($amount > $outstanding) {
                throw new DomainProblem('overpayment', 'The amount exceeds the outstanding balance', ['outstanding' => Billing::money($outstanding, $currency)]);
            }
            $left = $amount;
            $plan = [];
            foreach ($candidates as $inv) {
                if ($left === 0) {
                    break;
                }
                $take = min($left, Billing::balance($inv));
                $left -= $take;
                $plan[] = [$inv, $take];
            }

            return $plan;
        }
        $allocations = $b['allocations'];
        $byId = [];
        foreach ($candidates as $c) {
            $byId[$c->id] = $c;
        }
        if (count(array_unique(array_column($allocations, 'invoiceId'))) !== count($allocations)) {
            throw new DomainProblem('duplicate-allocation', 'An invoice appears twice');
        }
        $plan = [];
        foreach ($allocations as $a) {
            $inv = $byId[$a['invoiceId']] ?? throw new DomainProblem('invoice-not-payable', "Invoice {$a['invoiceId']} is not open for this student", ['invoiceId' => $a['invoiceId']]);
            if ($a['amount']['currency'] !== $currency || $a['amount']['amountMinor'] <= 0) {
                throw new DomainProblem('invalid-allocation', "Allocation amounts must be positive in {$currency}");
            }
            if ($a['amount']['amountMinor'] > Billing::balance($inv)) {
                throw new DomainProblem('allocation-exceeds-balance', "Allocation exceeds the balance of {$inv->number}", [
                    'invoiceId' => $inv->id, 'balance' => Billing::money(Billing::balance($inv), $inv->currency),
                ]);
            }
            $plan[] = [$inv, $a['amount']['amountMinor']];
        }
        if (array_sum(array_column($plan, 1)) !== $amount) {
            throw new DomainProblem('allocation-mismatch', 'Allocations must add up to the amount');
        }

        return $plan;
    }

    /**
     * Applies allocations, issues the receipt, writes the ledger and publishes finance.payment-posted.
     *
     * @param  Plan  $plan
     */
    public function post(Payment $payment, array $plan, ?string $offlineNumber, ?CashierShift $shift): Receipt
    {
        $today = $this->calendar->today();
        $tenant = $this->context->tenantId();
        foreach ($plan as [$inv, $amount]) {
            PaymentAllocation::query()->create(['payment_id' => $payment->id, 'invoice_id' => $inv->id, 'amount_minor' => $amount, 'reversed_minor' => 0]);
            $inv->paid_minor += $amount;
            Billing::refreshStatus($inv, $today);
            $inv->save();
            if ($inv->status === 'PAID') {
                $this->outbox->record(new InvoicePaid($tenant, $inv->id, $inv->student_id));
            }
        }
        $payment->status = 'POSTED';
        $payment->posted_at = $this->calendar->now();
        $payment->save();
        $receipt = $this->issueReceipt($payment, $offlineNumber, $shift);
        $this->ledger->credit($payment->student_id, 'PAYMENT', $payment->id, ['ar' => "سداد – إيصال {$receipt->number}", 'en' => "Payment – receipt {$receipt->number}"],
            $payment->amount_minor, $payment->currency, $this->calendar->localDate($payment->collected_at));
        $this->outbox->record(new PaymentPosted($tenant, $payment->id, $payment->student_id, $payment->amount_minor, $payment->currency, $receipt->number,
            array_map(static fn (array $p): string => $p[0]->id, $plan), $payment->method));

        return $receipt;
    }

    /**
     * Online receipts take the next number of the branch's yearly sequence under a row lock, so numbers are gap-free and
     * unique even with concurrent cashiers (AT-4.3). Offline receipts use a number from a block reserved for the shift.
     */
    private function issueReceipt(Payment $payment, ?string $offlineNumber, ?CashierShift $shift): Receipt
    {
        $year = $this->calendar->localDate($payment->posted_at ?? $this->calendar->now())->year;
        if ($offlineNumber !== null) {
            $number = trim($offlineNumber);
            if ($shift === null) {
                throw new DomainProblem('shift-required', 'Offline receipts belong to a shift');
            }
            $block = ReceiptBlock::query()->where('shift_id', $shift->id)->oldest()->get()->first(static function (ReceiptBlock $b) use ($number): bool {
                if (! str_starts_with($number, $b->prefix)) {
                    return false;
                }
                $rest = substr($number, strlen($b->prefix));

                return preg_match('/^[+-]?\d{1,18}$/', $rest) === 1 && (int) $rest >= $b->from_no && (int) $rest <= $b->to_no;
            }) ?? throw new DomainProblem('receipt-number-not-reserved', "Receipt {$number} is not in a block reserved for this shift", ['number' => $number]);
            if (Receipt::query()->where('number', $number)->exists()) {
                throw new ConflictProblem('receipt-number-used', "Receipt {$number} was already used", ['number' => $number]);
            }

            return Receipt::query()->create(['payment_id' => $payment->id, 'branch_id' => $block->branch_id, 'year' => $year, 'seq' => null, 'number' => $number, 'offline' => true]);
        }
        $seq = $this->sequences->next("RCPT:{$payment->branch_id}:{$year}");
        $number = sprintf('R-%s-%d-%06d', $this->branchCode($payment->branch_id), $year, $seq);

        return Receipt::query()->create(['payment_id' => $payment->id, 'branch_id' => $payment->branch_id, 'year' => $year, 'seq' => $seq, 'number' => $number, 'offline' => false]);
    }

    private function branchCode(string $branchId): string
    {
        return array_find($this->tenancy->branches(), static fn (BranchInfo $b): bool => $b->id === $branchId)->code ?? substr($branchId, 0, 8);
    }

    /** @return array{prefix: string, from: int, to: int} */
    public function reserveBlock(string $shiftId, string $deviceId, int $size): array
    {
        if ($size < 1 || $size > 100) {
            throw new DomainProblem('invalid-size', 'Block size must be 1–100');
        }
        $device = trim($deviceId);
        if ($device === '' || mb_strlen($device) > 64) {
            throw new DomainProblem('invalid-device', 'deviceId must be 1–64 characters');
        }
        $user = $this->context->require()->requireUser();

        return TenantDB::transaction(function () use ($shiftId, $device, $size, $user): array {
            $shift = CashierShift::query()->whereKey($shiftId)->where('cashier_id', $user)->first() ?? throw new NotFoundProblem('CashierShift', $shiftId);
            if ($shift->status !== 'OPEN') {
                throw new DomainProblem('shift-closed', 'The cashier shift is closed');
            }
            $year = $this->calendar->today()->year;
            [$from, $to] = $this->sequences->reserve("RBLK:{$shift->branch_id}:{$year}", $size);
            $prefix = "O-{$this->branchCode($shift->branch_id)}-{$year}-";
            ReceiptBlock::query()->create(['shift_id' => $shift->id, 'branch_id' => $shift->branch_id, 'device_id' => $device, 'prefix' => $prefix, 'from_no' => $from, 'to_no' => $to]);
            $this->audit->record('finance.receipt-block.reserve', 'CashierShift', $shift->id, after: ['from' => $from, 'to' => $to, 'device' => $device]);

            return ['prefix' => $prefix, 'from' => $from, 'to' => $to];
        });
    }

    // ---- listing ----

    /** @return array{items: list<array<string, mixed>>, nextCursor: string|null} */
    public function list(?string $studentId, ?string $shiftId, ?CarbonImmutable $from, ?CarbonImmutable $to, ?string $cursor, ?int $limit): array
    {
        if ($studentId !== null) {
            $this->access->requireStudent($studentId);
        }
        $size = max(1, min(200, $limit ?? 50));
        $start = $this->calendar->dayStart($from ?? CarbonImmutable::parse('2000-01-01', 'UTC'));
        $end = $this->calendar->dayStart(($to ?? CarbonImmutable::parse('9999-01-01', 'UTC'))->addDay());
        if ($cursor !== null && preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $cursor) !== 1) {
            throw new DomainProblem('invalid-cursor', 'Malformed cursor');
        }
        $q = Payment::query()->where('collected_at', '>=', Instant::toDb($start))->where('collected_at', '<', Instant::toDb($end));
        if ($studentId !== null) {
            $q->where('student_id', $studentId);
        }
        if ($shiftId !== null) {
            $q->where('shift_id', $shiftId);
        }
        if ($cursor !== null) {
            $q->where('id', '<', strtolower($cursor));
        }
        $branches = $this->access->branches();
        if ($branches !== null) {
            if ($branches === []) {
                return ['items' => [], 'nextCursor' => null];
            }
            $q->whereIn('branch_id', $branches);
        }
        $found = $q->orderByDesc('id')->limit($size * 4 + 1)->get()->all();
        $visible = array_values(array_filter($found, fn (Payment $p): bool => $this->access->visible($p->student_id, $p->branch_id)));
        $shown = array_slice($visible, 0, $size);
        $more = count($visible) > $size || count($found) > $size * 4;

        return ['items' => $this->dtos($shown), 'nextCursor' => $more && $shown !== [] ? $shown[count($shown) - 1]->id : null];
    }

    // ---- shifts (R20.4) ----

    /**
     * @param  MoneyInput  $float
     * @return array<string, mixed>
     */
    public function openShiftFor(string $branchId, array $float): array
    {
        $this->access->requireBranch($branchId);
        if ($float['amountMinor'] < 0) {
            throw new DomainProblem('invalid-amount', 'The opening float cannot be negative');
        }
        $user = $this->context->require()->requireUser();

        return TenantDB::transaction(function () use ($branchId, $float, $user): array {
            $existing = CashierShift::query()->where('cashier_id', $user)->where('branch_id', $branchId)->where('status', 'OPEN')->lockForUpdate()->first();
            if ($existing !== null) {
                throw new ConflictProblem('shift-already-open', 'You already have an open shift', ['shiftId' => $existing->id]);
            }
            $s = CashierShift::query()->create([
                'branch_id' => $branchId, 'cashier_id' => $user, 'opened_at' => $this->calendar->now(), 'opening_float_minor' => $float['amountMinor'],
                'currency' => Billing::currency($float['currency'])->code, 'status' => 'OPEN',
            ]);
            $this->audit->record('finance.shift.open', 'CashierShift', $s->id, after: ['float' => $s->opening_float_minor]);

            return $this->shiftDto($s);
        });
    }

    /**
     * Closes with the counted denominations; expected = float + cash in − cash refunded; variance = counted − expected.
     *
     * @param  list<array{valueMinor: int, count: int}>  $denominations
     * @return array<string, mixed>
     */
    public function closeShift(string $id, array $denominations, ?string $note): array
    {
        $user = $this->context->require()->requireUser();

        return TenantDB::transaction(function () use ($id, $denominations, $note, $user): array {
            $s = CashierShift::query()->whereKey($id)->lockForUpdate()->first();
            if ($s === null || $s->cashier_id !== $user) {
                throw new NotFoundProblem('CashierShift', $id);
            }
            if ($s->status !== 'OPEN') {
                throw new ConflictProblem('shift-closed', 'The shift is already closed');
            }
            if (array_any($denominations, static fn (array $d): bool => $d['valueMinor'] <= 0 || $d['count'] < 0)) {
                throw new DomainProblem('invalid-denomination', 'Denominations need a positive value and a non-negative count');
            }
            $counted = 0;
            foreach ($denominations as $d) {
                $counted += $d['valueMinor'] * $d['count'];
            }
            $expected = $this->expectedCash($s);
            $s->counted_denominations = array_map(static fn (array $d): array => ['valueMinor' => $d['valueMinor'], 'count' => $d['count']], $denominations);
            $s->counted_minor = $counted;
            $s->expected_minor = $expected;
            $s->variance_minor = $counted - $expected;
            $s->note = $note;
            $s->closed_at = $this->calendar->now();
            $s->status = 'CLOSED';
            $s->save();
            $this->audit->record('finance.shift.close', 'CashierShift', $s->id, after: ['expected' => $expected, 'counted' => $counted, 'variance' => $s->variance_minor]);

            return $this->shiftDto($s);
        });
    }

    /** @return list<array<string, mixed>> */
    public function listShifts(?CarbonImmutable $from, ?CarbonImmutable $to, ?string $branchId): array
    {
        if ($branchId !== null) {
            $this->access->requireBranch($branchId);
        }
        $today = $this->calendar->today();
        $branches = $this->access->branches();
        $q = CashierShift::query()->where('opened_at', '>=', Instant::toDb($this->calendar->dayStart($from ?? $today->subDays(30))))
            ->where('opened_at', '<', Instant::toDb($this->calendar->dayStart(($to ?? $today)->addDay())))->oldest('opened_at');
        if ($branchId !== null) {
            $q->where('branch_id', $branchId);
        }

        return array_values(array_map($this->shiftDto(...), array_filter($q->get()->all(), static fn (CashierShift $s): bool => $branches === null || in_array($s->branch_id, $branches, true))));
    }

    private function expectedCash(CashierShift $s): int
    {
        $cashIn = (int) Payment::query()->where('shift_id', $s->id)->where('method', 'CASH')->whereIn('status', self::SETTLED)->sum('amount_minor');
        $cashOut = (int) TenantDB::table('finance_payment_reversal', 'r')->join('finance_payment as p', 'p.id', '=', 'r.payment_id')
            ->where('r.shift_id', $s->id)->where('r.status', 'POSTED')->where('p.method', 'CASH')->whereNull('r.deleted_at')->sum('r.amount_minor');

        return $s->opening_float_minor + $cashIn + ($this->counter->of($s->id)['CASH'] ?? 0) - $cashOut;
    }

    /** @return array<string, mixed> */
    public function shiftDto(CashierShift $s): array
    {
        $byMethod = [];
        foreach (Payment::query()->where('shift_id', $s->id)->whereIn('status', self::SETTLED)->oldest()->orderBy('id')->get() as $p) {
            $byMethod[$p->method] = ($byMethod[$p->method] ?? 0) + $p->amount_minor - $p->refunded_minor;
        }
        foreach ($this->counter->of($s->id) as $m => $v) {
            $byMethod[$m] = ($byMethod[$m] ?? 0) + $v;
        }

        return [
            'id' => $s->id, 'branchId' => $s->branch_id, 'cashierId' => $s->cashier_id, 'openedAt' => Instant::toJson($s->opened_at),
            'closedAt' => $s->closed_at === null ? null : Instant::toJson($s->closed_at), 'openingFloat' => Billing::money($s->opening_float_minor, $s->currency),
            'expectedCash' => Billing::money($s->expected_minor ?? $this->expectedCash($s), $s->currency),
            'countedCash' => $s->counted_minor === null ? null : Billing::money($s->counted_minor, $s->currency),
            'variance' => $s->variance_minor === null ? null : Billing::money($s->variance_minor, $s->currency),
            'totalsByMethod' => $byMethod === [] ? new \stdClass : array_map(static fn (int $v): array => Billing::money($v, $s->currency), $byMethod),
            'status' => $s->status,
        ];
    }

    // ---- reversals (R20.5): requested by one person, approved by another ----

    /**
     * @param  MoneyInput|null  $amount
     * @return array<string, mixed>
     */
    public function requestReversal(string $paymentId, string $kind, ?array $amount, string $reason): array
    {
        return TenantDB::transaction(function () use ($paymentId, $kind, $amount, $reason): array {
            $p = Payment::query()->whereKey($paymentId)->lockForUpdate()->first() ?? throw new NotFoundProblem('Payment', $paymentId);
            $this->access->requireStudent($p->student_id);
            if (mb_strlen(trim($reason)) < 5) {
                throw new DomainProblem('reason-required', 'Give a reason of at least 5 characters');
            }
            if ($p->status !== 'POSTED' && $p->status !== 'PARTIALLY_REFUNDED') {
                throw new DomainProblem('not-reversible', 'Only posted payments can be reversed');
            }
            $left = $p->amount_minor - $p->refunded_minor;
            if ($kind === 'VOID') {
                if ($p->refunded_minor > 0) {
                    throw new DomainProblem('not-voidable', 'A partly refunded payment cannot be voided');
                }
                if ($amount !== null && $amount['amountMinor'] !== $p->amount_minor) {
                    throw new DomainProblem('void-is-full', 'A void reverses the full amount');
                }
                $value = $p->amount_minor;
            } else {
                if ($amount === null) {
                    throw new DomainProblem('amount-required', 'A refund needs an amount');
                }
                if ($amount['currency'] !== $p->currency || $amount['amountMinor'] <= 0 || $amount['amountMinor'] > $left) {
                    throw new DomainProblem('invalid-amount', "The refund must be positive and at most {$left} {$p->currency}", ['refundable' => Billing::money($left, $p->currency)]);
                }
                $value = $amount['amountMinor'];
            }
            if (PaymentReversal::query()->where('payment_id', $p->id)->where('status', 'REQUESTED')->exists()) {
                throw new ConflictProblem('reversal-pending', 'A reversal of this payment is already waiting for approval');
            }
            $r = PaymentReversal::query()->create([
                'payment_id' => $p->id, 'kind' => $kind, 'amount_minor' => $value, 'currency' => $p->currency, 'reason' => trim($reason), 'status' => 'REQUESTED',
                'requested_by' => $this->context->require()->requireUser(),
            ]);
            $this->audit->record('finance.payment.reversal-request', 'Payment', $p->id, after: ['kind' => $kind, 'amount' => $value]);

            return self::reversalDto($r);
        });
    }

    /** @return list<array<string, mixed>> */
    public function listReversals(?string $status): array
    {
        $q = PaymentReversal::query()->latest()->orderByDesc('id');
        if ($status !== null) {
            $q->where('status', $status);
        }
        $list = $q->get()->all();
        $payments = $list === [] ? collect() : Payment::query()->whereIn('id', array_unique(array_map(static fn (PaymentReversal $r): string => $r->payment_id, $list)))->get()->keyBy('id');

        return array_values(array_map(self::reversalDto(...), array_filter($list, function (PaymentReversal $r) use ($payments): bool {
            $p = $payments->get($r->payment_id);

            return $p instanceof Payment && $this->access->visible($p->student_id, $p->branch_id);
        })));
    }

    /** @return array<string, mixed> */
    public function reviewReversal(string $id, string $decision, ?string $comment): array
    {
        return TenantDB::transaction(function () use ($id, $decision, $comment): array {
            $r = PaymentReversal::query()->find($id) ?? throw new NotFoundProblem('PaymentReversal', $id);
            $p = Payment::query()->whereKey($r->payment_id)->lockForUpdate()->firstOrFail();
            $this->access->requireStudent($p->student_id);
            if ($r->status !== 'REQUESTED') {
                throw new ConflictProblem('already-reviewed', "The reversal was already {$r->status}");
            }
            $user = $this->context->require()->requireUser();
            if ($r->requested_by === $user) {
                throw new DomainProblem('self-approval', 'The requester cannot approve their own reversal');
            }
            $r->approved_by = $user;
            $r->decided_at = $this->calendar->now();
            $r->review_comment = $comment;
            switch ($decision) {
                case 'REJECT':
                case 'RETURN':
                    $r->status = 'REJECTED';
                    break;
                case 'APPROVE':
                    if ($r->amount_minor > $p->amount_minor - $p->refunded_minor) {
                        throw new DomainProblem('not-reversible', 'The payment no longer has that much to reverse');
                    }
                    $this->undoAllocations($p, $r->amount_minor);
                    $p->refunded_minor += $r->amount_minor;
                    $p->status = $p->refunded_minor === $p->amount_minor ? 'REVERSED' : 'PARTIALLY_REFUNDED';
                    $p->save();
                    $r->shift_id = $this->cashShiftFor($p, $r->requested_by);
                    $r->status = 'POSTED';
                    $label = $r->kind === 'VOID' ? ['ar' => 'إلغاء سداد', 'en' => 'Payment void'] : ['ar' => 'استرداد', 'en' => 'Refund'];
                    $this->ledger->debit($p->student_id, 'REVERSAL', $r->id, $label, $r->amount_minor, $r->currency);
                    /** @var list<string> $invoiceIds */
                    $invoiceIds = $p->invoice_ids;
                    $this->outbox->record(new PaymentReversed($this->context->tenantId(), $p->id, $r->id, $r->kind, $r->amount_minor, $r->currency, $invoiceIds));
                    break;
                default:
                    throw new DomainProblem('invalid-decision', "Unknown decision {$decision}");
            }
            $r->save();
            $this->audit->record('finance.payment.reversal-review', 'PaymentReversal', $r->id, after: ['status' => $r->status]);

            return self::reversalDto($r);
        });
    }

    /** Cash refunded leaves a drawer: the payment's shift while open, else the requester's open shift in that branch. */
    private function cashShiftFor(Payment $p, string $requester): ?string
    {
        if ($p->method !== 'CASH') {
            return null;
        }
        if ($p->shift_id !== null && CashierShift::query()->whereKey($p->shift_id)->value('status') === 'OPEN') {
            return $p->shift_id;
        }

        return $this->openShift($requester, $p->branch_id)?->id;
    }

    /** Takes money back from the most recently allocated invoices first, reopening them. */
    private function undoAllocations(Payment $p, int $amount): void
    {
        $left = $amount;
        $allocs = PaymentAllocation::query()->where('payment_id', $p->id)->latest()->orderByDesc('id')->get();
        $invs = $allocs->isEmpty() ? collect() : Invoice::query()->whereIn('id', $allocs->pluck('invoice_id')->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $today = $this->calendar->today();
        foreach ($allocs as $a) {
            if ($left === 0) {
                break;
            }
            $take = min($left, $a->amount_minor - $a->reversed_minor);
            if ($take <= 0) {
                continue;
            }
            $a->reversed_minor += $take;
            $a->save();
            $inv = $invs->get($a->invoice_id);
            if ($inv instanceof Invoice) {
                $inv->paid_minor -= $take;
                Billing::refreshStatus($inv, $today);
                $inv->save();
            }
            $left -= $take;
        }
    }

    // ---- views ----

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $p = Payment::query()->find($id);
        if ($p === null || ! $this->access->visible($p->student_id, $p->branch_id)) {
            throw new NotFoundProblem('Payment', $id);
        }

        return $this->dto($p);
    }

    /** @return array<string, mixed> */
    public function dto(Payment $p): array
    {
        return $this->dtos([$p])[0];
    }

    /**
     * @param  list<Payment>  $list
     * @return list<array<string, mixed>>
     */
    public function dtos(array $list): array
    {
        if ($list === []) {
            return [];
        }
        $ids = array_map(static fn (Payment $p): string => $p->id, $list);
        $allocs = PaymentAllocation::query()->whereIn('payment_id', $ids)->oldest()->orderBy('id')->get()->groupBy('payment_id');
        $receipts = Receipt::query()->whereIn('payment_id', $ids)->get()->keyBy('payment_id');

        return array_map(static function (Payment $p) use ($allocs, $receipts): array {
            $rec = $receipts->get($p->id);

            return [
                'studentId' => $p->student_id, 'method' => $p->method, 'amount' => Billing::money($p->amount_minor, $p->currency), 'payerGuardianId' => $p->payer_guardian_id,
                'shiftId' => $p->shift_id, 'reference' => $p->reference,
                'allocations' => $allocs->get($p->id, collect())->map(static fn (PaymentAllocation $a): array => [
                    'invoiceId' => $a->invoice_id, 'amount' => Billing::money($a->amount_minor - $a->reversed_minor, $p->currency),
                ])->values()->all(),
                'offlineReceiptNumber' => $rec instanceof Receipt && $rec->offline ? $rec->number : null, 'collectedAt' => Instant::toJson($p->collected_at), 'id' => $p->id,
                'status' => $p->status, 'receiptId' => $rec?->id, 'receiptNumber' => $rec?->number, 'postedAt' => $p->posted_at === null ? null : Instant::toJson($p->posted_at),
                'cashierId' => $p->cashier_id,
            ];
        }, $list);
    }

    /** @return array<string, mixed> */
    private static function reversalDto(PaymentReversal $r): array
    {
        return [
            'id' => $r->id, 'paymentId' => $r->payment_id, 'kind' => $r->kind, 'amount' => Billing::money($r->amount_minor, $r->currency), 'reason' => $r->reason,
            'status' => $r->status, 'requestedBy' => $r->requested_by, 'approvedBy' => $r->approved_by,
        ];
    }
}
