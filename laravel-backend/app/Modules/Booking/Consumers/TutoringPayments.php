<?php

declare(strict_types=1);

namespace App\Modules\Booking\Consumers;

use App\Modules\Booking\Bookings\BookingService;
use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use App\Platform\Tenancy\TenantDB;

/** Finance says an invoice is paid: confirm its seats (Kotlin `TutoringPaymentListener`). */
final readonly class TutoringPayments implements OutboxConsumer
{
    public function __construct(private BookingService $service) {}

    public static function name(): string
    {
        return 'booking.invoice-paid';
    }

    public static function eventTypes(): array
    {
        return ['finance.invoice-paid'];
    }

    public function handle(OutboxMessage $message): void
    {
        $invoice = $message->data()['invoiceId'] ?? null;
        if (is_string($invoice)) {
            TenantDB::transaction(fn () => $this->service->invoicePaid($invoice));
        }
    }
}
