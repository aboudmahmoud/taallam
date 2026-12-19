<?php

declare(strict_types=1);

namespace App\Modules\Finance\Events;

use App\Platform\Outbox\AbstractDomainEvent;

/** `finance.invoice-paid`: an invoice's balance reached zero (appeal and tutoring workflows wait for it). */
final readonly class InvoicePaid extends AbstractDomainEvent
{
    public const string TYPE = 'finance.invoice-paid';

    public function __construct(string $tenantId, public string $invoiceId, public string $studentId)
    {
        parent::__construct($tenantId, $invoiceId);
    }

    public function aggregateType(): string
    {
        return 'Invoice';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return ['invoiceId' => $this->invoiceId, 'studentId' => $this->studentId];
    }
}
