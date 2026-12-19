<?php

declare(strict_types=1);

namespace App\Modules\People\Usage;

use App\Modules\Tenancy\Api\UsageMeter;
use App\Modules\Tenancy\Api\UsageMetric;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;

/** This module's part of a tenant's daily usage (Kotlin `PeopleUsage`, R33.2): active students. Counts only. */
final readonly class PeopleUsage implements UsageMeter
{
    public function measure(CarbonImmutable $day): array
    {
        $to = $day->addDay()->toDateString();

        return [
            UsageMetric::ActiveStudents->value => TenantDB::table('people_student')->where('status', 'ACTIVE')->whereNull('deleted_at')->where('created_at', '<', $to)->count(),
        ];
    }
}
