<?php

declare(strict_types=1);

namespace App\Modules\Finance\Events;

use App\Platform\Outbox\AbstractDomainEvent;

/** `finance.payment-reversed`: a void or refund was approved and posted. */
final readonly class PaymentReversed extends AbstractDomainEvent
{
    public const string TYPE = 'finance.payment-reversed';

    /** @param list<string> $invoiceIds invoices the payment had been allocated to */
    public function __construct(
        string $tenantId,
        public string $paymentId,
        public string $reversalId,
        public string $kind,
        public int $amountMinor,
        public string $currency,
        public array $invoiceIds = [],
    ) {
        parent::__construct($tenantId, $paymentId);
    }

    public function aggregateType(): string
    {
        return 'Payment';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return [
            'paymentId' => $this->paymentId, 'reversalId' => $this->reversalId, 'kind' => $this->kind, 'amountMinor' => $this->amountMinor,
            'currency' => $this->currency, 'invoiceIds' => $this->invoiceIds,
        ];
    }
}
