<?php

declare(strict_types=1);

namespace App\Modules\Notification\Usage;

use App\Modules\Tenancy\Api\UsageMeter;
use App\Modules\Tenancy\Api\UsageMetric;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/** This module's part of a tenant's daily usage (Kotlin `NotificationUsage`, R33.2): text messages sent. Counts only. */
final readonly class NotificationUsage implements UsageMeter
{
    public function measure(CarbonImmutable $day): array
    {
        [$from, $to] = [$day->toDateString(), $day->addDay()->toDateString()];

        return [
            UsageMetric::SmsSent->value => TenantDB::table('notification_delivery')->where('channel', 'SMS')->where('status', 'SENT')->where('updated_at', '>=', $from)->where('updated_at', '<', $to)->count(),
        ];
    }
}
