<?php

declare(strict_types=1);

namespace App\Modules\Booking\Bookings;

use App\Modules\Finance\Api\ChargeRequest;
use App\Modules\Finance\FinanceApi;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;

/**
 * Finance calls of the booking rules, run as the system of the tenant with the caller's user and in the caller's
 * transaction (Kotlin `TaallamContext.runAsTenant`): the booking rules have already decided who may act. Allow-listed in
 * `tenancy.system_callers`.
 */
final readonly class TutoringFinance
{
    public function __construct(private FinanceApi $finance, private SystemAccess $system, private TenantContext $context) {}

    public function charge(ChargeRequest $request): string
    {
        return $this->sys(fn (): string => $this->finance->charge($request));
    }

    public function paidMinor(string $invoiceId): int
    {
        return $this->sys(fn (): int => $this->finance->paidMinor($invoiceId));
    }

    public function cancelCharge(string $invoiceId, string $reason): bool
    {
        return $this->sys(fn (): bool => $this->finance->cancelCharge($invoiceId, $reason));
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $block
     * @return T
     */
    private function sys(\Closure $block): mixed
    {
        $c = $this->context->require();

        return $this->system->asSystem($c->requireTenant(), 'tutoring billing', $block, $c->userId);
    }
}
