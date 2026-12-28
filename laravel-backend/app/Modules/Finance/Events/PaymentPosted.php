<?php

declare(strict_types=1);

namespace App\Modules\Finance\Events;

use App\Platform\Outbox\AbstractDomainEvent;

/** `finance.payment-posted`: a payment was posted with its receipt (guardians get the receipt, reports refresh). */
final readonly class PaymentPosted extends AbstractDomainEvent
{
    public const string TYPE = 'finance.payment-posted';

    /** @param list<string> $invoiceIds */
    public function __construct(
        string $tenantId,
        public string $paymentId,
        public string $studentId,
        public int $amountMinor,
        public string $currency,
        public string $receiptNumber,
        public array $invoiceIds,
        public string $method,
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
            'paymentId' => $this->paymentId, 'studentId' => $this->studentId, 'amountMinor' => $this->amountMinor, 'currency' => $this->currency,
            'receiptNumber' => $this->receiptNumber, 'invoiceIds' => $this->invoiceIds, 'method' => $this->method,
        ];
    }
}
