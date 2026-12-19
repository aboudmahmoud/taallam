<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass\Http\Controllers;

use App\Modules\Addons\LiveClass\LiveClassService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M34 live classes (Kotlin `LiveClassController`). */
final readonly class LiveClassController
{
    public function __construct(private LiveClassService $service) {}

    public function list(): JsonResponse
    {
        return response()->json($this->service->list(), 200, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function create(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['provider'], $b['startsAt'], $b['durationMinutes'])) {
            throw new MalformedBodyProblem;
        }

        return response()->json($this->service->create([
            'provider' => Binding::string($b['provider']), 'timetableEntryId' => Binding::optionalUuid($b['timetableEntryId'] ?? null),
            'tutoringSessionId' => Binding::optionalUuid($b['tutoringSessionId'] ?? null), 'startsAt' => Binding::instant($b['startsAt']), 'durationMinutes' => Binding::int($b['durationMinutes']),
        ]), 201, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function cancel(string $id): Response
    {
        $this->service->cancel(Binding::uuid($id));

        return response()->noContent();
    }
}
