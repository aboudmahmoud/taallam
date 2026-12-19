<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

use Carbon\CarbonImmutable;

/**
 * A module's part of a tenant's daily usage (Kotlin `UsageMeter`, R33.2). Called in the tenant's context; counts only,
 * never personal data. Tagged {@see self::TAG}.
 */
interface UsageMeter
{
    public const string TAG = 'tenancy.usage-meters';

    /** @return array<value-of<UsageMetric>, int> */
    public function measure(CarbonImmutable $day): array;
}
