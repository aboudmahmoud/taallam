<?php

declare(strict_types=1);

namespace App\Modules\Addons\Transport;

use App\Modules\Addons\Transport\Support\Eta;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\Api\StudentAccess;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\Api\TenantClock;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Security\Authz;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use stdClass;

/**
 * M34 transport (C9, Kotlin `TransportService`): routes with stops and riders; the driver's app posts positions, families see
 * their own bus and stop only. Positions are kept for a week, then deleted: they show where children are.
 *
 * @phpstan-type Stop array{id: string, name: string, lat: float, lng: float, ordinal: int, studentIds: list<string>}
 * @phpstan-type StopInput array{name: string, lat: float, lng: float, studentIds: list<string>}
 * @phpstan-type RouteInput array{branchId: string|null, name: array{ar: string, en: string|null}, vehiclePlate: string|null, driverStaffId: string|null,
 *     supervisorStaffId: string|null, capacity: int|null, stops: list<StopInput>}
 * @phpstan-type Trip array{id: string, routeId: string, direction: string, startedAt: CarbonImmutable, endedAt: CarbonImmutable|null}
 * @phpstan-type Position array{lat: float, lng: float, speedKmh: float|null, heading: float|null, at: CarbonImmutable}
 */
final readonly class TransportService
{
    private const int MAX_TRIP_HOURS = 4;

    private const int KEEP_DAYS = 7;

    private const int NEAR_MINUTES = 5;

    public function __construct(
        private StudentAccess $access,
        private TenantClock $clock,
        private PeopleApi $people,
        private NotificationApi $notifications,
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return array_values(array_filter(array_map($this->visible(...), $this->rows())));
    }

    /**
     * @param  RouteInput  $b
     * @return array<string, mixed>
     */
    public function save(?string $id, array $b): array
    {
        if ($id === null) {
            $branch = $this->access->branch($b['branchId']);
        } else {
            $branch = (string) $this->row($id)->branch_id;
            $this->access->requireBranch($branch);
        }
        if ($b['stops'] === [] || count($b['stops']) > 60) {
            throw new DomainProblem('stops-required', 'A route has 1 to 60 stops');
        }
        foreach ($b['stops'] as $s) {
            if (trim($s['name']) === '' || $s['lat'] < -90 || $s['lat'] > 90 || $s['lng'] < -180 || $s['lng'] > 180) {
                throw new DomainProblem('invalid-stop', 'Each stop needs a name and a place on the map');
            }
        }
        $riders = array_merge(...array_map(static fn (array $s): array => $s['studentIds'], $b['stops']));
        if (count($riders) !== count(array_unique($riders))) {
            throw new DomainProblem('student-twice', 'A student is on two stops');
        }
        if ($b['capacity'] !== null && ($b['capacity'] < 1 || count($riders) > $b['capacity'])) {
            throw new DomainProblem('bus-full', 'The bus has fewer seats than riders');
        }
        $branches = $this->people->studentBranches($riders);
        foreach ($riders as $r) {
            if (($branches[$r] ?? null) !== $branch) {
                throw new NotFoundProblem('Student', $r);
            }
        }
        $crew = array_values(array_filter([$b['driverStaffId'], $b['supervisorStaffId']]));
        $staff = $this->people->staff($crew);
        foreach ($crew as $c) {
            if (! isset($staff[$c])) {
                throw new NotFoundProblem('Staff', $c);
            }
        }
        $rid = $id ?? (string) Str::uuid7();
        $now = Instant::toDb($this->clock->now());
        $values = [
            'name' => json_encode($b['name'], JSON_UNESCAPED_UNICODE), 'vehicle_plate' => $b['vehiclePlate'] === null ? null : trim($b['vehiclePlate']),
            'driver_staff_id' => $b['driverStaffId'], 'supervisor_staff_id' => $b['supervisorStaffId'], 'capacity' => $b['capacity'], 'updated_at' => $now,
        ];
        TenantDB::transaction(function () use ($id, $rid, $branch, $values, $now, $riders, $b): void {
            if ($id === null) {
                TenantDB::insert('addon_transport_route', ['id' => $rid, 'branch_id' => $branch, ...$values, 'created_at' => $now, 'created_by' => $this->context->require()->userId]);
            } else {
                if ($this->activeTrip($rid) !== null) {
                    throw new ConflictProblem('trip-active', 'The bus is on a trip. Change the route after it ends');
                }
                TenantDB::table('addon_transport_route')->where('id', $rid)->update($values);
                TenantDB::table('addon_transport_rider')->where('route_id', $rid)->delete(); // riders go with their stops
                TenantDB::table('addon_transport_stop')->where('route_id', $rid)->delete();
            }
            if ($riders !== []) {
                $other = TenantDB::table('addon_transport_rider')->whereIn('student_id', $riders)->value('student_id');
                if ($other !== null) {
                    throw new ConflictProblem('student-has-route', 'A student already rides another bus', ['studentId' => (string) $other]);
                }
            }
            foreach ($b['stops'] as $i => $s) {
                $sid = (string) Str::uuid7();
                TenantDB::insert('addon_transport_stop', ['id' => $sid, 'route_id' => $rid, 'name' => trim($s['name']), 'lat' => $s['lat'], 'lng' => $s['lng'], 'ordinal' => $i + 1]);
                foreach ($s['studentIds'] as $student) {
                    TenantDB::insert('addon_transport_rider', ['student_id' => $student, 'route_id' => $rid, 'stop_id' => $sid]);
                }
            }
            $this->audit->record($id === null ? 'transport.route.create' : 'transport.route.update', 'BusRoute', $rid, after: ['stops' => count($b['stops']), 'riders' => count($riders)]);
        });

        return $this->visible($this->row($rid)) ?? throw new NotFoundProblem('BusRoute', $rid);
    }

    public function delete(string $id): void
    {
        $this->access->requireBranch((string) $this->row($id)->branch_id);
        if ($this->activeTrip($id) !== null) {
            throw new ConflictProblem('trip-active', 'The bus is on a trip');
        }
        TenantDB::transaction(function () use ($id): void {
            TenantDB::table('addon_transport_rider')->where('route_id', $id)->delete();
            TenantDB::table('addon_transport_route')->where('id', $id)->update(['deleted_at' => Instant::toDb($this->clock->now())]);
            $this->audit->record('transport.route.delete', 'BusRoute', $id);
        });
    }

    /**
     * Starts a trip; asking again while one runs returns the running one.
     *
     * @return array<string, mixed>
     */
    public function start(string $routeId, string $direction): array
    {
        $r = $this->row($routeId);
        $this->requireDriver($r);
        if (! in_array($direction, ['TO_SCHOOL', 'FROM_SCHOOL'], true)) {
            throw new DomainProblem('invalid-direction', 'The trip goes to or from school');
        }
        $running = $this->activeTrip($routeId);
        if ($running !== null) {
            return self::tripJson($this->trip($running));
        }
        $now = $this->clock->now();
        $id = (string) Str::uuid7();
        TenantDB::transaction(function () use ($routeId, $direction, $now, $id): void {
            TenantDB::table('addon_transport_trip')->where('route_id', $routeId)->whereNull('ended_at')->update(['ended_at' => Instant::toDb($now)]);
            TenantDB::table('addon_transport_position')->where('at', '<', Instant::toDb($now->subDays(self::KEEP_DAYS)))->delete();
            TenantDB::table('addon_transport_stop_visit')->where('at', '<', Instant::toDb($now->subDays(self::KEEP_DAYS)))->delete();
            try {
                TenantDB::insert('addon_transport_trip', [
                    'id' => $id, 'route_id' => $routeId, 'direction' => $direction, 'started_at' => Instant::toDb($now), 'started_by' => $this->context->require()->requireUser(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new ConflictProblem('trip-active', 'The trip was just started from another device');
            }
            $this->audit->record('transport.trip.start', 'BusTrip', $id, after: ['routeId' => $routeId, 'direction' => $direction]);
        });

        return self::tripJson($this->trip($id));
    }

    /** @return array<string, mixed> */
    public function end(string $tripId): array
    {
        $t = $this->trip($tripId);
        $this->requireDriver($this->row($t['routeId']));
        TenantDB::table('addon_transport_trip')->where('id', $tripId)->whereNull('ended_at')->update(['ended_at' => Instant::toDb($this->clock->now())]);

        return self::tripJson($this->trip($tripId));
    }

    /**
     * Positions from the driver's phone; repeats are ignored, so a phone that was offline can send what it saved.
     *
     * @param  list<Position>  $positions
     */
    public function post(string $tripId, array $positions): void
    {
        $t = $this->trip($tripId);
        $r = $this->row($t['routeId']);
        $this->requireDriver($r);
        $now = $this->clock->now();
        if ($t['endedAt'] !== null || $t['startedAt']->lessThan($now->subHours(self::MAX_TRIP_HOURS))) {
            throw new ConflictProblem('trip-ended', 'The trip has ended');
        }
        if (count($positions) > 500) {
            throw new DomainProblem('too-many-positions', 'Send at most 500 positions at a time');
        }
        $limit = $now->addSeconds(120);
        $earliest = $t['startedAt']->subSeconds(120);
        $good = array_filter($positions, static fn (array $p): bool => $p['lat'] >= -90 && $p['lat'] <= 90 && $p['lng'] >= -180 && $p['lng'] <= 180
            && ! $p['at']->greaterThan($limit) && ! $p['at']->lessThan($earliest));
        $stops = $this->stops((string) $r->id);
        TenantDB::transaction(function () use ($good, $stops, $tripId): void {
            foreach ($good as $p) {
                TenantDB::insertOrIgnore('addon_transport_position', [
                    'trip_id' => $tripId, 'at' => Instant::toDb($p['at']), 'lat' => $p['lat'], 'lng' => $p['lng'], 'speed_kmh' => $p['speedKmh'], 'heading' => $p['heading'],
                ]);
                foreach ($stops as $s) {
                    if (Eta::meters($p['lat'], $p['lng'], $s['lat'], $s['lng']) <= Eta::ARRIVED_METERS) {
                        TenantDB::insertOrIgnore('addon_transport_stop_visit', ['trip_id' => $tripId, 'stop_id' => $s['id'], 'at' => Instant::toDb($p['at'])]);
                    }
                }
            }
        });
        $this->announce($t, $r, $stops);
    }

    /** @return array{position: array<string, mixed>|null, etas: list<array{stopId: string, eta: string}>} */
    public function position(string $tripId): array
    {
        $t = $this->trip($tripId);
        $r = $this->row($t['routeId']);
        $route = $this->visible($r) ?? throw new NotFoundProblem('BusTrip', $tripId);
        if ($t['endedAt'] !== null) {
            return ['position' => null, 'etas' => []];
        }
        $mine = array_column($route['stops'], 'id');
        $live = $this->live($t, $this->stops((string) $r->id));

        // Other stops are other children's homes: their times stay private.
        return [
            'position' => $live['position'] === null ? null : self::positionJson($live['position']),
            'etas' => array_values(array_map(static fn (array $e): array => ['stopId' => $e['stopId'], 'eta' => Instant::toJson($e['eta'])],
                array_filter($live['etas'], static fn (array $e): bool => in_array($e['stopId'], $mine, true)))),
        ];
    }

    /**
     * Tells the families of a stop once per trip that the bus is a few minutes away.
     *
     * @param  Trip  $t
     * @param  list<Stop>  $stops
     */
    private function announce(array $t, stdClass $r, array $stops): void
    {
        $live = $this->live($t, $stops);
        $from = $live['position'];
        if ($from === null) {
            return;
        }
        $byId = array_column($stops, null, 'id');
        $name = json_decode((string) $r->name, true);
        foreach ($live['etas'] as $e) {
            if ($e['eta']->greaterThan($from['at']->addMinutes(self::NEAR_MINUTES))) {
                continue;
            }
            $stop = $byId[$e['stopId']];
            $users = array_values(array_unique(array_merge(...array_values($this->people->guardianUsers($stop['studentIds'])))));
            if ($users === []) {
                continue;
            }
            $this->notifications->notify(new NotificationRequest(
                $users, 'transport.bus-near', NotificationCategory::System,
                ['route.name' => (string) (is_array($name) ? ($name['ar'] ?? '') : ''), 'stop.name' => $stop['name'],
                    'minutes' => (string) max(1, intdiv((int) $from['at']->diffInSeconds($e['eta']), 60))],
                "bus:{$t['id']}:{$e['stopId']}", deepLink: 'taallam://bus',
            ));
        }
    }

    /**
     * @param  Trip  $t
     * @param  list<Stop>  $stops
     * @return array{position: Position|null, etas: list<array{stopId: string, eta: CarbonImmutable}>}
     */
    private function live(array $t, array $stops): array
    {
        $last = array_map(static fn (stdClass $p): array => [
            'lat' => (float) $p->lat, 'lng' => (float) $p->lng, 'speedKmh' => $p->speed_kmh === null ? null : (float) $p->speed_kmh,
            'heading' => $p->heading === null ? null : (float) $p->heading, 'at' => CarbonImmutable::parse((string) $p->at, 'UTC'),
        ], TenantDB::table('addon_transport_position')->where('trip_id', $t['id'])->orderByDesc('at')->limit(8)->get()->all());
        if ($last === []) {
            return ['position' => null, 'etas' => []];
        }
        $position = $last[0];
        $visited = TenantDB::table('addon_transport_stop_visit')->where('trip_id', $t['id'])->pluck('stop_id')->map(static fn (mixed $s): string => (string) $s)->all();
        $order = $t['direction'] === 'TO_SCHOOL' ? $stops : array_reverse($stops);
        // A stop the bus drove past without coming close counts as passed too.
        $lastVisited = -1;
        foreach ($order as $i => $s) {
            if (in_array($s['id'], $visited, true)) {
                $lastVisited = $i;
            }
        }
        $remaining = array_slice($order, $lastVisited + 1);
        $speeds = array_values(array_filter(array_column($last, 'speedKmh'), static fn (?float $v): bool => $v !== null));

        return ['position' => $position, 'etas' => Eta::estimate($position, $remaining, $speeds)];
    }

    /** @return list<stdClass> */
    private function rows(?string $id = null): array
    {
        return array_values(TenantDB::table('addon_transport_route')->whereNull('deleted_at')->when($id !== null, static fn ($q) => $q->where('id', $id))->oldest()->get()->all());
    }

    private function row(string $id): stdClass
    {
        return $this->rows($id)[0] ?? throw new NotFoundProblem('BusRoute', $id);
    }

    /** @return list<Stop> */
    private function stops(string $routeId): array
    {
        $riders = [];
        foreach (TenantDB::table('addon_transport_rider')->where('route_id', $routeId)->get(['stop_id', 'student_id'])->all() as $r) {
            $riders[(string) $r->stop_id][] = (string) $r->student_id;
        }

        return array_values(array_map(static fn (stdClass $s): array => [
            'id' => (string) $s->id, 'name' => (string) $s->name, 'lat' => (float) $s->lat, 'lng' => (float) $s->lng, 'ordinal' => (int) $s->ordinal,
            'studentIds' => $riders[(string) $s->id] ?? [],
        ], TenantDB::table('addon_transport_stop')->where('route_id', $routeId)->orderBy('ordinal')->get()->all()));
    }

    private function drives(stdClass $r): bool
    {
        if (! Authz::has('addons:transport:drive')) {
            return false;
        }
        $me = $this->access->staffId();

        return $me !== null && ($me === $r->driver_staff_id || $me === $r->supervisor_staff_id);
    }

    private function requireDriver(stdClass $r): void
    {
        if (! $this->drives($r)) {
            throw new ForbiddenProblem('not-the-driver', 'Only the driver or supervisor of this bus runs its trips');
        }
    }

    private function activeTrip(string $routeId): ?string
    {
        $id = TenantDB::table('addon_transport_trip')->where('route_id', $routeId)->whereNull('ended_at')
            ->where('started_at', '>', Instant::toDb($this->clock->now()->subHours(self::MAX_TRIP_HOURS)))->value('id');

        return $id === null ? null : (string) $id;
    }

    /** @return Trip */
    private function trip(string $id): array
    {
        $t = TenantDB::table('addon_transport_trip')->where('id', $id)->first() ?? throw new NotFoundProblem('BusTrip', $id);

        return [
            'id' => (string) $t->id, 'routeId' => (string) $t->route_id, 'direction' => (string) $t->direction, 'startedAt' => CarbonImmutable::parse((string) $t->started_at, 'UTC'),
            'endedAt' => $t->ended_at === null ? null : CarbonImmutable::parse((string) $t->ended_at, 'UTC'),
        ];
    }

    /**
     * The route as the caller may see it: a family sees its own children's stops only, never who else rides. Null when none of
     * it is theirs.
     *
     * @return array<string, mixed>|null
     */
    private function visible(stdClass $r): ?array
    {
        $family = $this->access->family();
        $stops = $this->stops((string) $r->id);
        if ($family === null) {
            if (! $this->access->inBranch((string) $r->branch_id)) {
                return null;
            }
            $shown = $stops;
        } else {
            $shown = [];
            foreach ($stops as $s) {
                $ours = array_values(array_filter($s['studentIds'], static fn (string $id): bool => in_array($id, $family, true)));
                if ($ours !== []) {
                    $shown[] = [...$s, 'studentIds' => $ours];
                }
            }
            if ($shown === []) {
                return null;
            }
        }

        return [
            'id' => (string) $r->id, 'branchId' => (string) $r->branch_id, 'name' => json_decode((string) $r->name, true), 'vehiclePlate' => $r->vehicle_plate,
            'driverStaffId' => $r->driver_staff_id, 'supervisorStaffId' => $r->supervisor_staff_id, 'capacity' => $r->capacity === null ? null : (int) $r->capacity,
            'stops' => $shown, 'activeTripId' => $this->activeTrip((string) $r->id), 'canDrive' => $this->drives($r),
        ];
    }

    /**
     * @param  Trip  $t
     * @return array<string, mixed>
     */
    private static function tripJson(array $t): array
    {
        return [
            'id' => $t['id'], 'routeId' => $t['routeId'], 'direction' => $t['direction'], 'startedAt' => Instant::toJson($t['startedAt']),
            'endedAt' => $t['endedAt'] === null ? null : Instant::toJson($t['endedAt']),
        ];
    }

    /**
     * @param  Position  $p
     * @return array<string, mixed>
     */
    private static function positionJson(array $p): array
    {
        return ['lat' => $p['lat'], 'lng' => $p['lng'], 'speedKmh' => $p['speedKmh'], 'heading' => $p['heading'], 'at' => Instant::toJson($p['at'])];
    }
}
