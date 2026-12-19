<?php

declare(strict_types=1);

namespace App\Modules\Finance\Sales;

use App\Modules\Finance\Api\CounterReceipt;
use App\Modules\Finance\Api\CounterSaleRequest;
use App\Modules\Finance\Models\CashierShift;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Finance\Support\NumberSequences;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Support\Str;

/**
 * Sales at the counter (Kotlin `CounterSalesService`): money taken in the cashier's shift with a receipt number, outside any
 * invoice. Runs inside the caller's tenant transaction.
 */
final readonly class CounterSales
{
    private const array METHODS = ['CASH', 'TRANSFER', 'CARD', 'WALLET', 'CHEQUE'];

    public function __construct(
        private NumberSequences $sequences,
        private FinanceCalendar $calendar,
        private TenancyApi $tenancy,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    public function record(CounterSaleRequest $request): CounterReceipt
    {
        $old = TenantDB::table('finance_counter_sale')->where('source_key', $request->sourceKey)->first(['id', 'number']);
        if ($old !== null) {
            return new CounterReceipt((string) $old->id, (string) $old->number);
        }
        if (! in_array($request->method, self::METHODS, true)) {
            throw new DomainProblem('invalid-method', 'The counter takes cash, card, transfer, wallet or cheque');
        }
        if ($request->amountMinor <= 0) {
            throw new DomainProblem('invalid-amount', 'The amount must be positive');
        }
        if (in_array($request->method, ['TRANSFER', 'CHEQUE', 'CARD'], true) && trim((string) $request->reference) === '') {
            throw new DomainProblem('reference-required', "A {$request->method} payment needs its reference");
        }
        $user = $this->context->require()->requireUser();
        $shift = CashierShift::query()->where('cashier_id', $user)->where('branch_id', $request->branchId)->where('status', 'OPEN')->first();
        if ($shift === null && $request->method === 'CASH') {
            throw new DomainProblem('shift-required', 'Open a cashier shift before collecting cash');
        }
        $year = $this->calendar->today()->year;
        $code = null;
        foreach ($this->tenancy->branches() as $b) {
            if ($b->id === $request->branchId) {
                $code = $b->code;
            }
        }
        $code ??= substr($request->branchId, 0, 8);
        $number = sprintf('S-%s-%d-%06d', $code, $year, $this->sequences->next("SALE:{$request->branchId}:{$year}"));
        $id = (string) Str::uuid7();
        TenantDB::insert('finance_counter_sale', [
            'id' => $id, 'branch_id' => $request->branchId, 'shift_id' => $shift?->id, 'cashier_id' => $user, 'student_id' => $request->studentId, 'method' => $request->method,
            'amount_minor' => $request->amountMinor, 'currency' => $request->currency, 'reference' => $request->reference === null ? null : trim($request->reference),
            'description' => json_encode($request->description, JSON_UNESCAPED_UNICODE), 'source_key' => $request->sourceKey, 'number' => $number,
            'at' => Instant::toDb($this->calendar->now()),
        ]);
        $this->audit->record('finance.counter-sale.record', 'CounterSale', $id, after: ['number' => $number, 'amount' => $request->amountMinor, 'method' => $request->method]);

        return new CounterReceipt($id, $number);
    }

    /** Cancels a sale and gives the money back, while the shift that took it is open. */
    public function void(string $id, string $reason): void
    {
        $sale = TenantDB::table('finance_counter_sale')->where('id', $id)->lockForUpdate()->first() ?? throw new NotFoundProblem('CounterSale', $id);
        if ($sale->voided_at !== null) {
            throw new ConflictProblem('already-voided', 'The sale was already cancelled');
        }
        // Once the drawer was counted, its total cannot change.
        if ($sale->method === 'CASH') {
            $shift = $sale->shift_id === null ? null : CashierShift::query()->whereKey($sale->shift_id)->lockForUpdate()->first();
            if ($shift?->status !== 'OPEN') {
                throw new DomainProblem('shift-closed', 'The shift that took this cash is closed');
            }
        }
        TenantDB::table('finance_counter_sale')->where('id', $id)->update([
            'voided_at' => Instant::toDb($this->calendar->now()), 'voided_by' => $this->context->require()->requireUser(), 'void_reason' => mb_substr(trim($reason), 0, 300),
        ]);
        $this->audit->record('finance.counter-sale.void', 'CounterSale', $id, after: ['reason' => $reason]);
    }
}
