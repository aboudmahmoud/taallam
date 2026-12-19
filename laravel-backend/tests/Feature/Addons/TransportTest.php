<?php

declare(strict_types=1);

/* Port of TransportIT (AT-12.x): only the bus's driver posts positions; a family sees its own stop, its arrival time, and one alert. */

use App\Platform\Outbox\OutboxRelay;
use Carbon\CarbonImmutable;
use Tests\Support\Academic\AttendanceClass;
use Tests\Support\Addons\AddonSchool;
use Tests\Support\Identity\CapturingOtpSender;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('lets families follow their own bus and stop only', function (): void {
    $a = AddonSchool::make('ad-bus', 1201, CapturingOtpSender::install(), 'transport');
    $driver = AttendanceClass::staff($a->s, 'السائق سعيد', '+201012010009');
    $role = $this->postJson('/api/v1/roles', ['key' => 'bus-driver', 'name' => AddonSchool::name('سائق'), 'permissions' => ['addons:transport:view', 'addons:transport:drive']], $a->owner)
        ->assertCreated()->json('id');
    $user = $this->getJson("/api/v1/staff/{$driver}", $a->owner)->assertOk()->json('userId');
    $this->postJson("/api/v1/users/{$user}/role-assignments", ['roleId' => $role, 'scopeType' => 'BRANCH', 'scopeId' => $a->s->branchId], $a->owner)->assertCreated();
    $drive = $a->signIn('+201012010009');

    $stop = static fn (string $n, float $lat, string ...$students): array => ['name' => $n, 'lat' => $lat, 'lng' => 31.25, 'studentIds' => $students];
    $body = ['name' => AddonSchool::name('خط مصر الجديدة'), 'vehiclePlate' => 'أ ب ج 123', 'driverStaffId' => $driver, 'capacity' => 2,
        'stops' => [$stop('ميدان روكسي', 30.09, $a->other), $stop('شارع الثورة', 30.10, $a->pupil)]];
    $this->postJson('/api/v1/addons/transport/routes', [...$body, 'capacity' => 1], $a->owner)->assertStatus(422)->assertJsonPath('code', 'bus-full');
    $this->postJson('/api/v1/addons/transport/routes', [...$body, 'stops' => []], $a->owner)->assertStatus(422)->assertJsonPath('code', 'stops-required');
    $route = $this->postJson('/api/v1/addons/transport/routes', $body, $a->owner)->assertCreated();
    $routeId = $route->json('id');
    expect($route->json('stops.1.studentIds'))->toBe([$a->pupil]);
    $this->postJson('/api/v1/addons/transport/routes', [...$body, 'name' => AddonSchool::name('خط آخر')], $a->owner)->assertStatus(409)->assertJsonPath('code', 'student-has-route');

    $seen = $this->getJson('/api/v1/addons/transport/routes', $a->parent)->assertOk()->json();
    expect($seen)->toHaveCount(1)->and(array_column($seen[0]['stops'], 'name'))->toBe(['شارع الثورة'])
        ->and(json_encode($seen))->not->toContain($a->other);

    $this->postJson("/api/v1/addons/transport/routes/{$routeId}/trips", ['direction' => 'TO_SCHOOL'], $a->owner)->assertForbidden()->assertJsonPath('code', 'not-the-driver');
    $this->postJson("/api/v1/addons/transport/routes/{$routeId}/trips", ['direction' => 'SIDEWAYS'], $drive)->assertStatus(422)->assertJsonPath('code', 'invalid-direction');
    $trip = $this->postJson("/api/v1/addons/transport/routes/{$routeId}/trips", ['direction' => 'TO_SCHOOL'], $drive)->assertCreated()->json('id');
    expect($this->postJson("/api/v1/addons/transport/routes/{$routeId}/trips", ['direction' => 'TO_SCHOOL'], $drive)->assertCreated()->json('id'))->toBe($trip);
    expect($this->getJson('/api/v1/addons/transport/routes', $drive)->assertOk()->json('0.activeTripId'))->toBe($trip)
        ->and($this->getJson('/api/v1/addons/transport/routes', $drive)->json('0.canDrive'))->toBeTrue();
    $this->putJson("/api/v1/addons/transport/routes/{$routeId}", $body, $a->owner)->assertStatus(409)->assertJsonPath('code', 'trip-active');

    $positions = "/api/v1/addons/transport/trips/{$trip}/positions";
    $at = static fn (float $lat, int $seconds): array => ['lat' => $lat, 'lng' => 31.25, 'speedKmh' => 30, 'at' => CarbonImmutable::now('UTC')->addSeconds($seconds)->toIso8601ZuluString()];
    $this->postJson($positions, [$at(30.09, 0)], $a->parent)->assertForbidden();
    $first = [$at(30.05, -20), $at(30.0901, 0)];
    $this->postJson($positions, $first, $drive)->assertNoContent();
    $this->postJson($positions, $first, $drive)->assertNoContent(); // a resend changes nothing

    // The first stop was reached; the second, 1.1 km on, is a few minutes away.
    $live = $this->getJson($positions, $a->parent)->assertOk()->json();
    expect($live['etas'])->toHaveCount(1)->and($live['etas'][0]['stopId'])->toBe($seen[0]['stops'][0]['id']);
    $eta = CarbonImmutable::parse($live['etas'][0]['eta']);
    expect($eta->isAfter(CarbonImmutable::now()))->toBeTrue()->and($eta->isBefore(CarbonImmutable::now()->addSeconds(300)))->toBeTrue();
    while (resolve(OutboxRelay::class)->relayOnce() > 0);
    expect(json_encode(AddonSchool::inbox($a->parent), JSON_UNESCAPED_UNICODE))->toContain('شارع الثورة');
    $this->postJson($positions, [$at(30.095, 1)], $drive);
    while (resolve(OutboxRelay::class)->relayOnce() > 0);
    expect(AddonSchool::inbox($a->parent))->toHaveCount(1);

    $this->postJson("/api/v1/addons/transport/trips/{$trip}/end", [], $drive)->assertOk();
    $this->postJson($positions, [$at(30.1, 2)], $drive)->assertStatus(409)->assertJsonPath('code', 'trip-ended');
    expect($this->getJson($positions, $a->parent)->assertOk()->json('etas'))->toBe([]);
    $this->deleteJson("/api/v1/addons/transport/routes/{$routeId}", [], $a->owner)->assertNoContent();
    expect($this->getJson('/api/v1/addons/transport/routes', $a->parent)->assertOk()->json())->toBe([]);

    // Switched off: the endpoints are closed.
    AddonSchool::flags($a->tenantId, ['transport' => false]);
    $this->getJson('/api/v1/addons/transport/routes', $a->owner)->assertNotFound();
});
