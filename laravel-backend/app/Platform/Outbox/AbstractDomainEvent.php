<?php

declare(strict_types=1);

namespace App\Platform\Outbox;

use App\Platform\Time\Instant;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Base for module events: the envelope (new UUIDv7 id, occurred now in UTC) plus the
 * event's own fields from {@see data()}. Payload = envelope + data, camelCase keys.
 */
abstract readonly class AbstractDomainEvent implements DomainEvent
{
    private string $eventId;

    private DateTimeImmutable $occurredAt;

    public function __construct(
        private string $tenantId,
        private string $aggregateId,
        ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        $this->eventId = $eventId ?? (string) Str::uuid7();
        $this->occurredAt = $occurredAt ?? Instant::now();
    }

    /** @return array<string, mixed> the event's own fields */
    abstract protected function data(): array;

    public function eventId(): string
    {
        return $this->eventId;
    }

    public function tenantId(): string
    {
        return $this->tenantId;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function aggregateId(): string
    {
        return $this->aggregateId;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            ...$this->data(),
            'eventId' => $this->eventId,
            'tenantId' => $this->tenantId,
            'occurredAt' => Instant::toJson($this->occurredAt),
            'aggregateType' => $this->aggregateType(),
            'aggregateId' => $this->aggregateId,
            'eventType' => $this->eventType(),
        ];
    }
}
