<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Queue\SystemJob;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\DB;

/**
 * One delivery of one event to one consumer (03 §4.5). Runs as the system actor of the
 * event's tenant (Kotlin `tx.asSystem(message.tenantId)`), in one transaction with the
 * `consumed_event` mark: the effect happens once, however often the job runs.
 *
 * Not audited per delivery (as in Kotlin): the outbox row is the record.
 */
#[SystemJob('outbox delivery: sets the event tenant itself')]
#[Backoff([1, 5, 30, 60, 300])]
#[Tries(10)]
final class DeliverOutboxEvent implements ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'outbox';

    public function __construct(public readonly OutboxMessage $message, public readonly string $consumer)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(TenantContext $context, OutboxConsumers $consumers, ConsumedEvents $consumed): void
    {
        $handler = $consumers->resolve($this->consumer);
        $system = new RequestContext(
            tenantId: $this->message->tenantId,
            permissions: ['*'],
            scope: AccessScope::tenant(),
            requestId: 'outbox:'.$this->message->eventId,
            systemReason: 'outbox:'.$this->consumer,
        );

        $context->runWith($system, fn () => DB::transaction(function () use ($consumed, $handler): void {
            if (! $consumed->markFirstDelivery($this->consumer, $this->message->eventId)) {
                return;
            }
            $handler->handle($this->message);
        }));
    }
}
