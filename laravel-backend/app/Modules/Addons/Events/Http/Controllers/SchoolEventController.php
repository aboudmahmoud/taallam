<?php

declare(strict_types=1);

namespace App\Modules\Addons\Events\Http\Controllers;

use App\Modules\Addons\Events\EventService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** M34 events and trips (Kotlin `SchoolEventController`). */
final readonly class SchoolEventController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(private EventService $service) {}

    public function list(): JsonResponse
    {
        return self::json($this->service->list());
    }

    public function create(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['kind'], $b['title'], $b['startsAt'])) {
            throw new MalformedBodyProblem;
        }
        $fee = null;
        if (isset($b['fee'])) {
            $f = Binding::object($b['fee']);
            if (! isset($f['amountMinor'], $f['currency'])) {
                throw new MalformedBodyProblem;
            }
            $fee = ['amountMinor' => Binding::int($f['amountMinor']), 'currency' => Binding::string($f['currency'])];
        }

        return self::json($this->service->create([
            'branchId' => Binding::optionalUuid($b['branchId'] ?? null), 'kind' => Binding::string($b['kind']), 'title' => Binding::text($b['title']),
            'description' => Binding::optionalText($b['description'] ?? null), 'startsAt' => Binding::instant($b['startsAt']), 'endsAt' => Binding::optionalInstant($b['endsAt'] ?? null),
            'location' => Binding::optionalString($b['location'] ?? null), 'fee' => $fee, 'requiresConsent' => Binding::optionalBool($b['requiresConsent'] ?? null),
            'consentDeadline' => Binding::optionalInstant($b['consentDeadline'] ?? null),
            'audienceClassIds' => array_map(Binding::uuid(...), isset($b['audienceClassIds']) ? Binding::list($b['audienceClassIds']) : []),
            'capacity' => Binding::optionalInt($b['capacity'] ?? null),
        ]), 201);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['reason'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->cancel(Binding::uuid($id), Binding::string($b['reason'])));
    }

    public function consents(string $id): JsonResponse
    {
        return self::json($this->service->consentsOf(Binding::uuid($id)));
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['studentId'], $b['consent'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->answer(Binding::uuid($id), Binding::uuid($b['studentId']), Binding::bool($b['consent']), Binding::optionalString($b['note'] ?? null)), 201);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
