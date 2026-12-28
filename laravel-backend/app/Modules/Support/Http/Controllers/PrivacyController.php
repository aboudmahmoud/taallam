<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Modules\Support\Privacy\PrivacyService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Data-subject requests (Kotlin `PrivacyController`). Not behind the support feature: these rights do not depend on the institution's plan. */
final readonly class PrivacyController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private PrivacyService $service) {}

    public function list(): JsonResponse
    {
        return response()->json($this->service->list(), 200, [], self::JSON);
    }

    public function create(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['kind'], $b['subjectUserId'])) {
            throw new MalformedBodyProblem;
        }

        return response()->json($this->service->create(Binding::string($b['kind']), Binding::uuid($b['subjectUserId']), Binding::optionalString($b['details'] ?? null)), 201, [], self::JSON);
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['status'])) {
            throw new MalformedBodyProblem;
        }
        $match = $request->headers->get('If-Match');
        $expected = is_string($match) && preg_match('/^(?:W\/)?"?(\d+)"?$/', trim($match), $m) === 1 ? (int) $m[1] : null;
        $r = $this->service->answer(Binding::uuid($id), Binding::string($b['status']), Binding::optionalString($b['response'] ?? null),
            Binding::optionalUuid($b['resultFileId'] ?? null), $expected);

        return response()->json($r, 200, [], self::JSON)->setEtag((string) $r['version']);
    }
}
