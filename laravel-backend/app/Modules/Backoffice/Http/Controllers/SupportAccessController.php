<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Http\Controllers;

use App\Modules\Backoffice\Plans\SubscriptionService;
use App\Modules\Backoffice\Support\SupportAccessService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** An institution's side of the platform (Kotlin `SupportAccessController`): its subscription invoices and who from support may look inside. */
final readonly class SupportAccessController
{
    public function __construct(private SupportAccessService $support, private SubscriptionService $plans, private TenantContext $context) {}

    public function invoices(): JsonResponse
    {
        return self::json($this->plans->invoices($this->context->require()->requireTenant()));
    }

    public function list(): JsonResponse
    {
        return self::json($this->support->list());
    }

    public function request(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['tenantId'], $b['reason'], $b['durationMinutes'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->support->request([
            'tenantId' => Binding::uuid($b['tenantId']), 'reason' => Binding::string($b['reason']), 'durationMinutes' => Binding::int($b['durationMinutes']),
        ]), 201);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['decision'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->support->decide(Binding::uuid($id), Binding::string($b['decision']), Binding::optionalString($b['comment'] ?? null)));
    }

    public function revoke(string $id): JsonResponse
    {
        return self::json($this->support->revoke(Binding::uuid($id)));
    }

    public function open(string $id): JsonResponse
    {
        return self::json($this->support->open(Binding::uuid($id)));
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], PlatformController::JSON);
    }
}
