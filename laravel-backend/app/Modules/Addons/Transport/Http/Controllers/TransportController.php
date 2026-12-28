<?php

declare(strict_types=1);

namespace App\Modules\Addons\Transport\Http\Controllers;

use App\Modules\Addons\Transport\TransportService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M34 transport (Kotlin `TransportController`). */
final readonly class TransportController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private TransportService $service) {}

    public function routes(): JsonResponse
    {
        return self::json($this->service->list());
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->service->save(null, self::route($request)), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return self::json($this->service->save(Binding::uuid($id), self::route($request)));
    }

    public function delete(string $id): Response
    {
        $this->service->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function start(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['direction'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->start(Binding::uuid($id), Binding::string($b['direction'])), 201);
    }

    public function end(string $id): JsonResponse
    {
        return self::json($this->service->end(Binding::uuid($id)));
    }

    public function post(Request $request, string $id): Response
    {
        $positions = array_map(static function (mixed $p): array {
            $p = Binding::object($p);
            if (! isset($p['lat'], $p['lng'], $p['at'])) {
                throw new MalformedBodyProblem;
            }

            return [
                'lat' => self::number($p['lat']), 'lng' => self::number($p['lng']), 'speedKmh' => isset($p['speedKmh']) ? self::number($p['speedKmh']) : null,
                'heading' => isset($p['heading']) ? self::number($p['heading']) : null, 'at' => Binding::instant($p['at']),
            ];
        }, Binding::list($request->json()->all()));
        $this->service->post(Binding::uuid($id), $positions);

        return response()->noContent();
    }

    public function position(string $id): JsonResponse
    {
        return self::json($this->service->position(Binding::uuid($id)));
    }

    /** @return array{branchId: string|null, name: array{ar: string, en: string|null}, vehiclePlate: string|null, driverStaffId: string|null, supervisorStaffId: string|null, capacity: int|null, stops: list<array{name: string, lat: float, lng: float, studentIds: list<string>}>} */
    private static function route(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['name'], $b['stops'])) {
            throw new MalformedBodyProblem;
        }

        return [
            'branchId' => Binding::optionalUuid($b['branchId'] ?? null), 'name' => Binding::text($b['name']), 'vehiclePlate' => Binding::optionalString($b['vehiclePlate'] ?? null),
            'driverStaffId' => Binding::optionalUuid($b['driverStaffId'] ?? null), 'supervisorStaffId' => Binding::optionalUuid($b['supervisorStaffId'] ?? null),
            'capacity' => Binding::optionalInt($b['capacity'] ?? null),
            'stops' => array_map(static function (mixed $s): array {
                $s = Binding::object($s);
                if (! isset($s['name'], $s['lat'], $s['lng'])) {
                    throw new MalformedBodyProblem;
                }

                return [
                    'name' => Binding::string($s['name']), 'lat' => self::number($s['lat']), 'lng' => self::number($s['lng']),
                    'studentIds' => array_map(Binding::uuid(...), isset($s['studentIds']) ? Binding::list($s['studentIds']) : []),
                ];
            }, Binding::list($b['stops'])),
        ];
    }

    private static function number(mixed $v): float
    {
        if (! is_int($v) && ! is_float($v)) {
            throw new MalformedBodyProblem;
        }

        return (float) $v;
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
