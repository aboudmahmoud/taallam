<?php

declare(strict_types=1);

namespace App\Modules\Grading\Consumers;

use App\Modules\Grading\Appeals\AppealService;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;

/** Appeal fees: a paid invoice releases the appeal for review (Kotlin `AppealPaymentListener`). */
final readonly class AppealPayments implements OutboxConsumer
{
    public function __construct(private AppealService $service) {}

    public static function name(): string
    {
        return 'grading.appeal-payment';
    }

    public static function eventTypes(): array
    {
        return ['finance.invoice-paid'];
    }

    public function handle(OutboxMessage $message): void
    {
        $invoice = $message->data()['invoiceId'] ?? null;
        if (is_string($invoice)) {
            $this->service->invoicePaid($invoice);
        }
    }
}
