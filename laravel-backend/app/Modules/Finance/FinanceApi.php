<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\Api\CounterReceipt;
use App\Modules\Finance\Api\CounterSaleRequest;
use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Billing\ChargeAdjustments;
use App\Modules\Finance\Sales\CounterSales;

/** Public interface of the finance module (Kotlin `FinanceApi` and `ChargeAdjustments`, M19–M22). Call inside a tenant transaction. */
final readonly class FinanceApi
{
    public function __construct(private Billing $billing, private ChargeAdjustments $adjustments, private CounterSales $counter) {}

    /** Creates (or returns, for a repeated source key) an invoice and returns its id. */
    public function charge(ChargeRequest $request): string
    {
        return $this->billing->charge($request);
    }

    /** Whether the invoice is fully paid (appeal workflows wait for payment). */
    public function isPaid(string $invoiceId): bool
    {
        return $this->billing->isPaid($invoiceId);
    }

    /** How much of the invoice has been paid (net of refunds). */
    public function paidMinor(string $invoiceId): int
    {
        return $this->adjustments->paidMinor($invoiceId);
    }

    /** Voids an invoice nothing was paid on; false (and nothing changed) when it was paid in part or in full. */
    public function cancelCharge(string $invoiceId, string $reason): bool
    {
        return $this->adjustments->cancelCharge($invoiceId, $reason);
    }

    /**
     * Requests a refund of up to `$amountMinor` of the invoice's payments, as the current user; each waits for a second
     * person's approval (R20.5). Returns the reversal ids.
     *
     * @return list<string>
     */
    public function requestRefund(string $invoiceId, int $amountMinor, string $reason): array
    {
        return $this->adjustments->requestRefund($invoiceId, $amountMinor, $reason);
    }

    /** Records a counter sale in the cashier's shift (or returns the receipt of a repeated source key). */
    public function recordCounterSale(CounterSaleRequest $request): CounterReceipt
    {
        return $this->counter->record($request);
    }

    /** Cancels a counter sale and gives the money back, while the shift that took it is open. */
    public function voidCounterSale(string $id, string $reason): void
    {
        $this->counter->void($id, $reason);
    }
}
