<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Api;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/** The current tenant's clock and money settings (Kotlin `AddonAccess.now/zone/today/currency/weekend`). */
final readonly class TenantClock
{
    public function __construct(private TenancyApi $tenancy, private TenantContext $context) {}

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public function zone(): string
    {
        $zone = $this->settings()?->timeZone;
        try {
            return $zone === null ? 'Africa/Cairo' : (new DateTimeZone($zone))->getName();
        } catch (Throwable) {
            return 'Africa/Cairo';
        }
    }

    /** Today in the tenant's zone, as a UTC midnight date. */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->now()->setTimezone($this->zone())->toDateString(), 'UTC');
    }

    public function currency(): string
    {
        return $this->settings()->currency ?? 'EGP';
    }

    /** @return list<int> ISO days (1 = Monday) */
    public function weekend(): array
    {
        return $this->settings()->weekendDays ?? [5, 6];
    }

    /** "2027-01-07 16:00" in the tenant's zone, for messages. */
    public function shown(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone($this->zone())->format('Y-m-d H:i');
    }

    private function settings(): ?TenantSettings
    {
        $tenant = $this->context->tenantIdOrNull();

        return $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings;
    }
}
