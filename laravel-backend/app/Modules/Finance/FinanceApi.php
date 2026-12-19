<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\Billing\Billing;

/** Public interface of the finance module (Kotlin `FinanceApi`, M19–M22). Call inside a tenant transaction. */
final readonly class FinanceApi
{
    public function __construct(private Billing $billing) {}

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
}
