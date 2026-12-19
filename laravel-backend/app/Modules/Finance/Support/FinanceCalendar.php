<?php

declare(strict_types=1);

namespace App\Modules\Finance\Support;

use App\Modules\Tenancy\Api\TenantSettings;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Tenant-local calendar and currency (Kotlin `FinanceCalendar`, TenantSettings). Dates are midnight UTC like every LocalDate here. */
final readonly class FinanceCalendar
{
    public function __construct(private TenancyApi $tenancy, private TenantContext $context) {}

    public function zone(): string
    {
        return $this->settings()->timeZone ?? 'Africa/Cairo';
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public function currency(): string
    {
        return $this->settings()->currency ?? 'EGP';
    }

    /** The instant the school's day starts. */
    public function dayStart(CarbonImmutable $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day->toDateString(), $this->zone())->utc();
    }

    /** The school's date at an instant. */
    public function localDate(CarbonImmutable $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at->setTimezone($this->zone())->toDateString(), 'UTC');
    }

    private function settings(): ?TenantSettings
    {
        $tenant = $this->context->tenantIdOrNull();

        return $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings;
    }
}
