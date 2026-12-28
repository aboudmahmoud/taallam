<?php

declare(strict_types=1);

namespace App\Modules\Notification\Delivery;

/** A delivery claimed for sending, with its notification's text. */
final readonly class Claimed
{
    public function __construct(
        public string $id,
        public string $channel,
        public ?string $deviceId,
        public ?string $content,
        public int $attempts,
        public string $userId,
        public string $notificationId,
        public string $title,
        public string $body,
        public string $eventKey,
        public ?string $deepLink,
        public bool $critical,
    ) {}
}
