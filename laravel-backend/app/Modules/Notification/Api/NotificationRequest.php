<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

/**
 * Something to tell `$userIds` (Kotlin `NotificationRequest`). `$eventKey` selects the templates (per channel and the
 * recipient's language); `$variables` fill them (`{{student.name}}`). `$dedupKey` makes a repeated request for the same
 * recipient a no-op.
 */
final readonly class NotificationRequest
{
    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $variables
     * @param  array<string, mixed>  $payload
     * @param  list<NotificationChannel>  $extraChannels  used in addition to the reader's own channels, when the sender asked for them
     */
    public function __construct(
        public array $userIds,
        public string $eventKey,
        public NotificationCategory $category,
        public array $variables,
        public string $dedupKey,
        public ?string $deepLink = null,
        public NotificationPriority $priority = NotificationPriority::Normal,
        public array $payload = [],
        public array $extraChannels = [],
    ) {}
}
