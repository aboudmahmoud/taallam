<?php

declare(strict_types=1);

namespace App\Modules\Addons\Canteen\Consumers;

use App\Modules\Addons\Canteen\CanteenService;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use App\Platform\Tenancy\TenantDB;

/** Finance says a top-up was paid, or its payment taken back (Kotlin `CanteenPaymentListener`). */
final readonly class CanteenPayments implements OutboxConsumer
{
    public function __construct(private CanteenService $service) {}

    public static function name(): string
    {
        return 'addons.canteen';
    }

    public static function eventTypes(): array
    {
        return ['finance.invoice-paid', 'finance.payment-reversed'];
    }

    public function handle(OutboxMessage $message): void
    {
        $data = $message->data();
        $invoices = $message->eventType === 'finance.invoice-paid' ? [$data['invoiceId'] ?? null] : (is_array($data['invoiceIds'] ?? null) ? $data['invoiceIds'] : []);
        TenantDB::transaction(function () use ($invoices): void {
            foreach ($invoices as $invoice) {
                if (is_string($invoice)) {
                    $this->service->invoiceChanged($invoice);
                }
            }
        });
    }
}
