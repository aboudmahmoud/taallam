<?php

declare(strict_types=1);

use App\Modules\Addons\Transport\Support\Eta;
use Carbon\CarbonImmutable;

it('measures great-circle distances and estimates arrivals at a recent speed', function (): void {
    expect(Eta::meters(30.0, 31.25, 30.01, 31.25))->toBeGreaterThan(1100.0)->toBeLessThan(1120.0);
    $from = ['lat' => 30.0, 'lng' => 31.25, 'at' => CarbonImmutable::parse('2027-01-01T08:00:00Z')];
    $etas = Eta::estimate($from, [['id' => 'a', 'lat' => 30.01, 'lng' => 31.25], ['id' => 'b', 'lat' => 30.02, 'lng' => 31.25]], [0.0, 36.0, 36.0]);
    // 1112 m × 1.3 at 36 km/h = 144 s; then 45 s at the stop and the same again.
    expect($etas[0]['eta']->toIso8601ZuluString())->toBe('2027-01-01T08:02:24Z')
        ->and($etas[1]['eta']->toIso8601ZuluString())->toBe('2027-01-01T08:05:33Z');
    // Standing still is ignored: the default speed is used.
    expect(Eta::estimate($from, [['id' => 'a', 'lat' => 30.0, 'lng' => 31.25]], [0.0])[0]['eta']->equalTo($from['at']))->toBeTrue();
});
