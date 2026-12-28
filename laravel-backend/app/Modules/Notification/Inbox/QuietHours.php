<?php

declare(strict_types=1);

namespace App\Modules\Notification\Inbox;

use DateTimeImmutable;
use DateTimeZone;

/** Push and SMS wait for the end of the user's quiet hours (which may span midnight); critical messages do not wait. */
final class QuietHours
{
    /** `$from`/`$to` are HH:MM[:SS] in the institution's time zone. */
    public static function after(?string $from, ?string $to, DateTimeImmutable $now, string $zone): DateTimeImmutable
    {
        if ($from === null || $to === null || self::seconds($from) === self::seconds($to)) {
            return $now;
        }
        $local = $now->setTimezone(new DateTimeZone($zone));
        $t = self::seconds($local->format('H:i:s'));
        $f = self::seconds($from);
        $e = self::seconds($to);
        $inside = $f < $e ? ($t >= $f && $t < $e) : ($t >= $f || $t < $e);
        if (! $inside) {
            return $now;
        }
        [$h, $m, $s] = array_map(intval(...), explode(':', strlen($to) === 5 ? $to.':00' : $to));
        $end = $local->setTime($h, $m, $s);
        if ($end <= $local) {
            $end = $end->modify('+1 day');
        }

        return $end->setTimezone(new DateTimeZone('UTC'));
    }

    private static function seconds(string $time): int
    {
        $p = array_map(intval(...), explode(':', $time));

        return $p[0] * 3600 + ($p[1] ?? 0) * 60 + ($p[2] ?? 0);
    }
}
