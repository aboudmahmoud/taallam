<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A student opened a published item for the first time (Kotlin `ContentViewed`, R27.1). */
final readonly class ContentViewed extends AbstractDomainEvent
{
    public const string TYPE = 'content.viewed';

    public function __construct(string $tenantId, public string $contentId, public string $studentId, public CarbonImmutable $viewedAt)
    {
        parent::__construct($tenantId, $contentId, occurredAt: $viewedAt);
    }

    public function aggregateType(): string
    {
        return 'ContentItem';
    }

    public function eventType(): string
    {
        return self::TYPE;
    }

    protected function data(): array
    {
        return ['contentId' => $this->contentId, 'studentId' => $this->studentId, 'viewedAt' => Instant::toJson($this->viewedAt)];
    }
}
