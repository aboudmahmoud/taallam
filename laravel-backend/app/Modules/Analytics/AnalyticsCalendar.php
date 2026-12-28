<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/** Tenant-local dates for facts and rules (Kotlin `AnalyticsCalendar`). */
final readonly class AnalyticsCalendar
{
    public function __construct(private TenancyApi $tenancy, private TenantContext $context) {}

    public function zone(): string
    {
        $tenant = $this->context->tenantIdOrNull();
        $tz = $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->timeZone;

        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Africa/Cairo';
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Instant::now());
    }

    public function today(): CarbonImmutable
    {
        // The local date as a plain date (UTC midnight), so it compares with the dates of periods and buckets.
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }

    /** The tenant-local day of an instant, as Y-m-d. */
    public function dayOf(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone($this->zone())->toDateString();
    }
}
