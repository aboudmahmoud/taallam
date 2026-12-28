<?php

declare(strict_types=1);

namespace App\Modules\Notification;

use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\Inbox\NotificationService;

/** Public interface of the notification module (M25, Kotlin `NotificationApi`). Must be called in the tenant's context. */
final readonly class NotificationApi
{
    public function __construct(private NotificationService $service) {}

    /** Stores the in-app notifications and queues push/SMS deliveries, which are sent after the transaction commits. Returns how many were new. */
    public function notify(NotificationRequest $request): int
    {
        return $this->service->notify($request);
    }
}
