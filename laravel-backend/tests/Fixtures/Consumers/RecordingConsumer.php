<?php

declare(strict_types=1);

namespace Tests\Fixtures\Consumers;

use App\Platform\Outbox\OutboxConsumer;
use App\Platform\Outbox\OutboxMessage;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Records each handled delivery of `test.widget-created`; can be told to fail. */
final class RecordingConsumer implements OutboxConsumer
{
    public static int $failures = 0;

    public function __construct(private readonly TenantContext $context) {}

    public static function name(): string
    {
        return 'test.recorder';
    }

    public static function eventTypes(): array
    {
        return ['test.widget-created'];
    }

    public function handle(OutboxMessage $message): void
    {
        DB::table('test_delivery')->insert([
            'consumer' => self::name(),
            'event_id' => $message->eventId,
            'event_tenant_id' => $message->tenantId,
            'context_tenant_id' => $this->context->tenantIdOrNull(),
        ]);

        if (self::$failures > 0) {
            self::$failures--;
            throw new RuntimeException('consumer failed on purpose');
        }
    }
}
