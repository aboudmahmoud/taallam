<?php

declare(strict_types=1);

namespace App\Platform\Delayed;

use App\Platform\Outbox\DomainEvent;
use App\Platform\Tenancy\Exceptions\CrossTenantWrite;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Events published only after a delay unless cancelled first (Kotlin `DelayedEvents`, e.g.
 * "student absent" held back so a correction can cancel it). Scheduling again with the same
 * key replaces the pending event (new due time, payload and type). Due events move to the
 * outbox ({@see DelayedEventRelay}), so consumers see them like any other event.
 *
 * All methods run in the caller's transaction (MANDATORY) and only for the context's tenant.
 */
final readonly class DelayedEvents
{
    public const string TABLE = 'platform_delayed_event';

    public function __construct(private TenantContext $context) {}

    public function schedule(string $key, DomainEvent $event, DateTimeInterface $dueAt): void
    {
        $this->guard($event->tenantId());

        DB::table(self::TABLE)->upsert([[
            'id' => (string) Str::uuid7(),
            'tenant_id' => $event->tenantId(),
            'dedup_key' => $key,
            'due_at' => Instant::toDb($dueAt),
            'event_type' => $event->eventType(),
            'aggregate_type' => $event->aggregateType(),
            'aggregate_id' => $event->aggregateId(),
            'payload' => json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'status' => 'PENDING',
            'created_at' => Instant::toDb(Instant::now()),
        ]], ['tenant_id', 'pending_key'], ['due_at', 'payload', 'event_type']);
    }

    /** Cancels the pending event with `$key`; returns whether one was pending. */
    public function cancel(string $tenantId, string $key): bool
    {
        $this->guard($tenantId);

        return $this->pending($tenantId, $key)->update(['status' => 'CANCELLED']) > 0;
    }

    public function isPending(string $tenantId, string $key): bool
    {
        $this->guard($tenantId);

        return $this->pending($tenantId, $key)->exists();
    }

    private function pending(string $tenantId, string $key): Builder
    {
        return DB::table(self::TABLE)->where('tenant_id', $tenantId)->where('dedup_key', $key)->where('status', 'PENDING');
    }

    private function guard(string $tenantId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Delayed events are scheduled inside the transaction of the change');
        }
        $current = $this->context->current();
        if ($current === null) {
            throw new TenantContextMissing('No context for a delayed event');
        }
        if ($current->tenantId !== null && $current->tenantId !== $tenantId) {
            throw new CrossTenantWrite("Delayed event of tenant {$tenantId} outside its tenant");
        }
    }
}
