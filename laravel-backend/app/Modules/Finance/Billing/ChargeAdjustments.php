<?php

declare(strict_types=1);

namespace App\Modules\Finance\Billing;

use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentAllocation;
use App\Modules\Finance\Models\PaymentReversal;
use App\Modules\Finance\Payments\PaymentService;
use App\Modules\Finance\Support\Ledger;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\NotFoundProblem;

/**
 * Changes other modules make to the charges they raised (Kotlin `ChargeAdjustmentsService`): how much was paid, voiding an
 * unpaid invoice, and asking for a refund of a paid one. Call inside a tenant transaction.
 */
final readonly class ChargeAdjustments
{
    public function __construct(private PaymentService $payments, private Ledger $ledger, private AuditTrail $audit) {}

    private function invoice(string $id): Invoice
    {
        return Invoice::query()->find($id) ?? throw new NotFoundProblem('Invoice', $id);
    }

    /** How much of the invoice has been paid (net of refunds). */
    public function paidMinor(string $invoiceId): int
    {
        return $this->invoice($invoiceId)->paid_minor;
    }

    /** Voids an invoice nothing was paid on; returns false (and changes nothing) when it was paid in part or in full. */
    public function cancelCharge(string $invoiceId, string $reason): bool
    {
        $inv = $this->invoice($invoiceId);
        if ($inv->status === 'VOID') {
            return true;
        }
        if ($inv->paid_minor > 0) {
            return false;
        }
        $open = $inv->total_minor - $inv->discount_minor;
        $inv->status = 'VOID';
        $inv->save();
        if ($open > 0) {
            $this->ledger->credit($inv->student_id, 'ADJUSTMENT', $inv->id, ['ar' => "إلغاء فاتورة {$inv->number}", 'en' => "Invoice {$inv->number} voided"], $open, $inv->currency);
        }
        $this->audit->record('finance.invoice.void', 'Invoice', $inv->id, after: ['reason' => $reason]);

        return true;
    }

    /**
     * Requests a refund of up to `$amountMinor` from the payments allocated to the invoice, as the current user. The refund
     * waits for a second person's approval like any reversal (R20.5). Returns the reversal ids requested.
     *
     * @return list<string>
     */
    public function requestRefund(string $invoiceId, int $amountMinor, string $reason): array
    {
        $inv = $this->invoice($invoiceId);
        $left = min($amountMinor, $inv->paid_minor);
        if ($left <= 0) {
            return [];
        }
        $allocations = PaymentAllocation::query()->where('invoice_id', $inv->id)->get();
        $payments = Payment::query()->whereIn('id', $allocations->pluck('payment_id')->unique()->values()->all())->get()->keyBy('id');
        // Newest payments first, each refunded at most by what it put on this invoice and still holds.
        $sorted = $allocations->sortByDesc(static fn (PaymentAllocation $a): string => $payments->get($a->payment_id)?->posted_at?->format('Y-m-d H:i:s.u') ?? '');
        $requested = [];
        foreach ($sorted as $a) {
            if ($left <= 0) {
                break;
            }
            $p = $payments->get($a->payment_id);
            if ($p === null || ($p->status !== 'POSTED' && $p->status !== 'PARTIALLY_REFUNDED')) {
                continue;
            }
            if (PaymentReversal::query()->where('payment_id', $p->id)->where('status', 'REQUESTED')->exists()) {
                continue;
            }
            $can = min($left, $a->amount_minor - $a->reversed_minor, $p->amount_minor - $p->refunded_minor);
            if ($can <= 0) {
                continue;
            }
            $r = $this->payments->requestReversal($p->id, 'REFUND', ['amountMinor' => $can, 'currency' => $p->currency], $reason);
            $requested[] = (string) $r['id'];
            $left -= $can;
        }

        return $requested;
    }
}
