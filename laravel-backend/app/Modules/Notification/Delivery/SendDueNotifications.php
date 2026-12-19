<?php

declare(strict_types=1);

namespace App\Modules\Notification\Delivery;

use App\Platform\Queue\SystemJob;
use App\Platform\Time\Instant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Sends what is due for one tenant soon after a notification was stored (Kotlin `DeliveryDispatcher.dispatchSoon`). */
#[SystemJob('notification dispatch: names its tenant, the dispatcher acts as its system user')]
final class SendDueNotifications implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $tenantId) {}

    public function handle(DeliveryDispatcher $dispatcher): void
    {
        try {
            $dispatcher->sendDue($this->tenantId, Instant::now());
        } catch (Throwable $e) {
            // The sweep retries what is left; a failed dispatch must not fail the request that notified.
            Log::error("Notification dispatch failed for tenant {$this->tenantId}: ".$e->getMessage());
        }
    }
}
