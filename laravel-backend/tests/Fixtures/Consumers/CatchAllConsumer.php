<?php

declare(strict_types=1);

namespace Tests\Fixtures\Consumers;

use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** A projection-like consumer of every event type. */
final readonly class CatchAllConsumer implements OutboxConsumer
{
    public function __construct(private TenantContext $context) {}

    public static function name(): string
    {
        return 'test.all';
    }

    public static function eventTypes(): array
    {
        return ['*'];
    }

    public function handle(OutboxMessage $message): void
    {
        DB::table('test_delivery')->insert([
            'consumer' => self::name(),
            'event_id' => $message->eventId,
            'event_tenant_id' => $message->tenantId,
            'context_tenant_id' => $this->context->tenantIdOrNull(),
        ]);
    }
}
