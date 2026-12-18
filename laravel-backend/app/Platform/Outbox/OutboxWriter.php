<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Writes events in the caller's transaction (Kotlin `OutboxWriter`, propagation MANDATORY):
 * the event exists exactly when the business change it describes was committed (03 D10).
 *
 * Fail-closed: outside a transaction it throws; an event of another tenant than the
 * context's is refused; without any context it throws. A platform or system path without
 * a tenant (e.g. provisioning a tenant) may write events of any tenant.
 */
final readonly class OutboxWriter
{
    public const string TABLE = 'platform_outbox_event';

    public function __construct(private TenantContext $context) {}

    public function record(DomainEvent $event): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Outbox events must be written inside the transaction of the change');
        }

        $current = $this->context->current();
        if ($current === null) {
            throw new TenantContextMissing('No context for outbox event '.$event->eventType());
        }
        if ($current->tenantId !== null && $current->tenantId !== $event->tenantId()) {
            throw new CrossTenantWrite("Event {$event->eventType()} belongs to tenant {$event->tenantId()}, not to the context tenant");
        }

        DB::table(self::TABLE)->insert([
            'id' => $event->eventId(),
            'tenant_id' => $event->tenantId(),
            'aggregate_type' => $event->aggregateType(),
            'aggregate_id' => $event->aggregateId(),
            'event_type' => $event->eventType(),
            'payload' => json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'occurred_at' => Instant::toDb($event->occurredAt()),
            'attempts' => 0,
        ]);
    }
}
