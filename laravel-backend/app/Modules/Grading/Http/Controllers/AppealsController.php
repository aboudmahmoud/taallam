<?php

declare(strict_types=1);

namespace App\Modules\Grading\Http\Controllers;

use App\Modules\Grading\Appeals\AppealService;
use App\Modules\Grading\Support\Num;
use App\Platform\Http\Binding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Appeals and grading settings (M18, Kotlin `GradingController`). */
final readonly class AppealsController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private AppealService $appeals) {}

    public function list(Request $request): JsonResponse
    {
        $status = $request->query('status');
        $cursor = $request->query('cursor');

        return self::json($this->appeals->list(
            $status === null ? null : Binding::enum($status, AppealService::STATUSES), $cursor === null ? null : strtolower(Binding::uuid($cursor)),
            Binding::optionalInt($request->query('limit')),
        ));
    }

    public function file(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->appeals->file(self::optionalId($b['markId'] ?? null), Binding::string($b['reason'] ?? null), self::optionalId($b['assessmentId'] ?? null),
            self::optionalId($b['studentId'] ?? null)), 201);
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->appeals->transition(strtolower(Binding::uuid($id)), [
            'action' => Binding::enum($b['action'] ?? null, AppealService::ACTIONS),
            'remarkerIds' => array_map(static fn (mixed $x): string => strtolower(Binding::uuid($x)), isset($b['remarkerIds']) ? Binding::list($b['remarkerIds']) : []),
            'remarkValue' => Num::field($b['remarkValue'] ?? null),
            'decision' => isset($b['decision']) ? Binding::enum($b['decision'], AppealService::STATUSES) : null,
            'reason' => Binding::optionalString($b['reason'] ?? null),
        ]));
    }

    public function settings(): JsonResponse
    {
        return self::json($this->appeals->settings());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());

        return self::json($this->appeals->saveSettings([
            'appealWindowDays' => isset($b['appealWindowDays']) ? Binding::int($b['appealWindowDays']) : 7,
            'appealFeeMinor' => isset($b['appealFeeMinor']) ? Binding::int($b['appealFeeMinor']) : 0,
            'currency' => isset($b['currency']) ? Binding::string($b['currency']) : 'EGP',
        ]));
    }

    private static function optionalId(mixed $v): ?string
    {
        return $v === null ? null : strtolower(Binding::uuid($v));
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
