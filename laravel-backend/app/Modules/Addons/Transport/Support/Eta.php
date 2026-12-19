<?php

declare(strict_types=1);

namespace App\Modules\Addons\Transport\Support;

use Carbon\CarbonImmutable;

/** Arrival estimates from the last position (Kotlin `Eta`): straight-line distances stretched to road length, at the bus's recent speed. */
final class Eta
{
    public const float ARRIVED_METERS = 150.0;

    private const float ROAD_FACTOR = 1.3;

    private const float DEFAULT_KMH = 25.0;

    private const float MIN_KMH = 10.0;

    private const int DWELL_SECONDS = 45;

    public static function meters(float $aLat, float $aLng, float $bLat, float $bLng): float
    {
        $dLat = deg2rad($bLat - $aLat);
        $dLng = deg2rad($bLng - $aLng);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($aLat)) * cos(deg2rad($bLat)) * sin($dLng / 2) ** 2;

        return 2 * 6_371_000.0 * asin(sqrt($h));
    }

    /**
     * @param  array{lat: float, lng: float, at: CarbonImmutable}  $from
     * @param  list<array{id: string, lat: float, lng: float}>  $remaining  stops in the order the bus visits them
     * @param  list<float>  $speeds  recent readings in km/h (standing still is ignored)
     * @return list<array{stopId: string, eta: CarbonImmutable}>
     */
    public static function estimate(array $from, array $remaining, array $speeds): array
    {
        $moving = array_values(array_filter($speeds, static fn (float $s): bool => $s > 3));
        sort($moving);
        $kmh = max(self::MIN_KMH, $moving === [] ? self::DEFAULT_KMH : $moving[intdiv(count($moving), 2)]);
        [$lat, $lng, $at] = [$from['lat'], $from['lng'], $from['at']];
        $out = [];
        foreach ($remaining as $s) {
            $at = $at->addSeconds((int) (self::meters($lat, $lng, $s['lat'], $s['lng']) * self::ROAD_FACTOR / ($kmh / 3.6)));
            [$lat, $lng] = [$s['lat'], $s['lng']];
            $out[] = ['stopId' => $s['id'], 'eta' => $at];
            $at = $at->addSeconds(self::DWELL_SECONDS);
        }

        return $out;
    }
}
