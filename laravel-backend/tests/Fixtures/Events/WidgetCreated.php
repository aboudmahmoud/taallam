<?php

declare(strict_types=1);

namespace Tests\Fixtures\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use DateTimeImmutable;

final readonly class WidgetCreated extends AbstractDomainEvent
{
    public function __construct(string $tenantId, string $widgetId, public string $name, ?DateTimeImmutable $occurredAt = null)
    {
        parent::__construct($tenantId, $widgetId, occurredAt: $occurredAt);
    }

    public function aggregateType(): string
    {
        return 'Widget';
    }

    public function eventType(): string
    {
        return 'test.widget-created';
    }

    protected function data(): array
    {
        return ['widgetId' => $this->aggregateId(), 'name' => $this->name];
    }
}
