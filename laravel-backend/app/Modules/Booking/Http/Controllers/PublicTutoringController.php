<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers;

use App\Modules\Booking\Learners\LearnerService;
use App\Modules\Booking\Offerings\OfferingService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Public tutoring endpoints (Kotlin `PublicTutoringController`, R26.1, R26.2): the catalog and learner signup. The tenant comes from its code. */
final readonly class PublicTutoringController
{
    public function __construct(private OfferingService $offerings, private LearnerService $learners) {}

    public function catalog(Request $request): JsonResponse
    {
        $code = $request->header('X-Tenant-Code');
        if (! is_string($code) || $code === '') {
            throw new MalformedBodyProblem;
        }
        $uuid = static fn (string $name): ?string => is_string($v = $request->query($name)) ? Binding::uuid($v) : null;
        $date = static fn (string $name): mixed => is_string($v = $request->query($name)) ? Binding::date($v) : null;

        return response()->json($this->offerings->catalog($code, $uuid('subjectId'), $uuid('gradeNodeId'), $uuid('teacherId'), $date('from'), $date('to')),
            200, [], TutoringController::JSON);
    }

    public function register(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['tenantCode'], $b['challengeId'], $b['code'], $b['fullName'], $b['birthDate'])) {
            throw new MalformedBodyProblem;
        }
        $agent = $request->userAgent();
        $tokens = $this->learners->register([
            'tenantCode' => Binding::string($b['tenantCode']), 'challengeId' => Binding::uuid($b['challengeId']), 'code' => Binding::string($b['code']),
            'fullName' => Binding::string($b['fullName']), 'birthDate' => Binding::date($b['birthDate']),
            'guardianPhone' => Binding::optionalString($b['guardianPhone'] ?? null), 'locale' => Binding::optionalString($b['locale'] ?? null),
        ], $request->ip(), $agent === null ? null : mb_substr($agent, 0, 120));

        return response()->json($tokens, 201, [], TutoringController::JSON);
    }
}
