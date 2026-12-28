<?php

declare(strict_types=1);

namespace App\Modules\Identity\Usage;

use App\Modules\Tenancy\Api\UsageMeter;
use App\Modules\Tenancy\Api\UsageMetric;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/** This module's part of a tenant's daily usage (Kotlin `IdentityPlatformSupport.measure`, R33.2): users seen that day. Counts only. */
final readonly class IdentityUsage implements UsageMeter
{
    public function measure(CarbonImmutable $day): array
    {
        [$from, $to] = [$day->toDateString(), $day->addDay()->toDateString()];

        return [
            UsageMetric::ActiveUsers->value => TenantDB::table('identity_user_session')->where('last_seen_at', '>=', $from)->where('created_at', '<', $to)->distinct()->count('user_id'),
        ];
    }
}
