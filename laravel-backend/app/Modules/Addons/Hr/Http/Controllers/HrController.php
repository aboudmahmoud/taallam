<?php

declare(strict_types=1);

namespace App\Modules\Addons\Hr\Http\Controllers;

use App\Modules\Addons\Hr\LeaveService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M34 HR (Kotlin `HrController`). */
final readonly class HrController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(private LeaveService $service) {}

    public function list(Request $request): JsonResponse
    {
        return self::json($this->service->list(self::query($request, 'status')));
    }

    public function request(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['kind'], $b['from'], $b['to'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->request([
            'staffId' => Binding::optionalUuid($b['staffId'] ?? null), 'kind' => Binding::string($b['kind']), 'from' => Binding::date($b['from']), 'to' => Binding::date($b['to']),
            'reason' => Binding::optionalString($b['reason'] ?? null),
        ]), 201);
    }

    public function review(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['decision'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->review(Binding::uuid($id), Binding::string($b['decision']), Binding::optionalString($b['comment'] ?? null)));
    }

    public function cancel(string $id): JsonResponse
    {
        return self::json($this->service->cancel(Binding::uuid($id)));
    }

    public function balance(Request $request): JsonResponse
    {
        $staff = self::query($request, 'staffId');
        $year = self::query($request, 'year');
        if ($year !== null && preg_match('/^\d{1,4}$/', $year) !== 1) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->balance($staff === null ? null : Binding::uuid($staff), $year === null ? null : (int) $year));
    }

    public function settings(): JsonResponse
    {
        return self::json($this->service->settings());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['annualDays'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->saveSettings(Binding::int($b['annualDays'])));
    }

    private static function query(Request $request, string $name): ?string
    {
        $v = $request->query($name);
        if ($v !== null && ! is_string($v)) {
            throw new MalformedBodyProblem;
        }

        return $v;
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
