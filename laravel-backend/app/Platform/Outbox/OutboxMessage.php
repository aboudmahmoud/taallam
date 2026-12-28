<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

/** The envelope delivered to consumers (Kotlin `OutboxMessage`); `payload` is the event JSON. */
final readonly class OutboxMessage
{
    public function __construct(
        public string $eventId,
        public string $eventType,
        public string $tenantId,
        public string $aggregateType,
        public string $aggregateId,
        public string $occurredAt,
        public string $payload,
    ) {}

    /** @return array<string, mixed> */
    public function data(): array
    {
        $data = json_decode($this->payload, true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }
}
