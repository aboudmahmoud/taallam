<?php

declare(strict_types=1);

namespace App\Modules\Notification\Templates;

use App\Modules\Notification\Api\NotificationChannel;

/** Contract schema NotificationTemplate. */
final readonly class Template
{
    public function __construct(
        public ?string $id,
        public string $eventKey,
        public NotificationChannel $channel,
        public string $locale,
        public ?string $subject,
        public string $body,
        public bool $isOverride = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'eventKey' => $this->eventKey, 'channel' => $this->channel->value, 'locale' => $this->locale, 'subject' => $this->subject,
            'body' => $this->body, 'isOverride' => $this->isOverride,
        ];
    }
}
