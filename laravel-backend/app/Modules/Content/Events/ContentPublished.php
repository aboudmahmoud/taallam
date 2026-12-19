<?php

declare(strict_types=1);

namespace App\Modules\Content\Events;

use App\Platform\Outbox\AbstractDomainEvent;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;

/** A new version of a content item reached classes; the students are told (Kotlin `ContentPublished`, R6.2). */
final readonly class ContentPublished extends AbstractDomainEvent
{
    public const string TYPE = 'content.published';

    /**
     * @param  list<string>  $classIds
     * @param  array<string, string|null>  $title
     */
    public function __construct(string $tenantId, public string $contentId, public int $versionNumber, public array $classIds, public array $title, public CarbonImmutable $visibleFrom)
    {
        parent::__construct($tenantId, $contentId);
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
        return [
            'contentId' => $this->contentId, 'versionNumber' => $this->versionNumber, 'classIds' => $this->classIds, 'title' => $this->title,
            'visibleFrom' => Instant::toJson($this->visibleFrom),
        ];
    }
}
