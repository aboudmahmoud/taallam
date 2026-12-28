<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/** Tenant-local time for tutoring (Kotlin `TutoringCalendar`): session times shown to people, months for packages and settlements. */
final readonly class TutoringCalendar
{
    public function __construct(private TenancyApi $tenancy, private TenantContext $context) {}

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::instance(Instant::now());
    }

    public function zone(): string
    {
        $tenant = $this->context->tenantIdOrNull();
        $tz = $tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->timeZone;

        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Africa/Cairo';
    }

    /** The local date as a plain date (UTC midnight). */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->zone())->toDateString(), 'UTC');
    }

    /** The local date of an instant, as a plain date. */
    public function dateOf(DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::instance($at)->setTimezone($this->zone())->toDateString(), 'UTC');
    }

    /** The local month of an instant, as `Y-m`. */
    public function month(DateTimeInterface $at): string
    {
        return CarbonImmutable::instance($at)->setTimezone($this->zone())->format('Y-m');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the month's first local midnight and the next month's, in UTC */
    public function monthRange(string $month): array
    {
        $start = CarbonImmutable::parse("{$month}-01 00:00:00", $this->zone());

        return [$start->utc(), $start->addMonthNoOverflow()->utc()];
    }

    /** E.g. "الخميس 7 يناير 2027 16:00", in the tenant's zone. */
    public function label(DateTimeInterface $at, string $locale): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone($this->zone());
        $local->locale(str_starts_with($locale, 'en') ? 'en' : 'ar');

        return $local->translatedFormat('l j F Y H:i');
    }

    public function currency(): string
    {
        $tenant = $this->context->tenantIdOrNull();

        return ($tenant === null ? null : $this->tenancy->tenantInfo($tenant)?->settings->currency) ?? 'EGP';
    }
}
