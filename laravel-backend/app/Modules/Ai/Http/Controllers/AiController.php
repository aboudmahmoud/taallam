<?php

declare(strict_types=1);

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Internal\AiService;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The institution's agreement to AI processing (Kotlin `AiController`, C6). */
final readonly class AiController
{
    public function __construct(private AiService $service) {}

    public function settings(): JsonResponse
    {
        return response()->json($this->service->settings());
    }

    public function accept(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return response()->json($this->service->accept(Binding::string($b['termsVersion'] ?? null), Binding::optionalInt($b['dailyLimit'] ?? null)));
    }

    public function withdraw(): Response
    {
        $this->service->withdraw();

        return response()->noContent();
    }
}
