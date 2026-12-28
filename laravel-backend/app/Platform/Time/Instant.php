<?php

declare(strict_types=1);

namespace App\Platform\Time;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Instants as the Kotlin side writes them (05 §2): JSON in Java `Instant.toString()` form —
 * UTC with `Z`, the fraction printed in groups of 3 digits only as far as needed
 * (`…08:00:00Z`, `…08:00:00.120Z`, `…08:00:00.123456Z`); in the database as
 * `DATETIME(6)` text in UTC.
 */
final class Instant
{
    public static function now(): DateTimeImmutable
    {
        return CarbonImmutable::now('UTC')->toDateTimeImmutable();
    }

    public static function toJson(DateTimeInterface $at): string
    {
        $utc = DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));
        $micros = (int) $utc->format('u');
        $fraction = match (true) {
            $micros === 0 => '',
            $micros % 1000 === 0 => sprintf('.%03d', intdiv($micros, 1000)),
            default => sprintf('.%06d', $micros),
        };

        return $utc->format('Y-m-d\TH:i:s').$fraction.'Z';
    }

    public static function toDb(DateTimeInterface $at): string
    {
        return DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public static function fromDb(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }
}
