<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Auth\TokenPair;
use App\Modules\Identity\Models\UserSession;
use App\Platform\Http\Input;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Time\Instant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/** The caller's sessions and role context (Kotlin `AuthController.switchContext/sessions/revokeSession`). */
final readonly class SessionsController
{
    public function __construct(private AuthService $auth, private TenantContext $context) {}

    /** `POST /api/v1/auth/context` {assignmentId}: new tokens in another role assignment. */
    public function switchContext(Request $request): TokenPair
    {
        $body = $request->validate(['assignmentId' => ['nullable', 'uuid']]);

        return $this->auth->switchContext(strtolower(Input::string($body, 'assignmentId') ?? throw new InvalidArgumentException('assignmentId is required')));
    }

    /**
     * `GET /api/v1/auth/sessions` (contract `Session`).
     *
     * @return list<array<string, mixed>>
     */
    public function sessions(): array
    {
        $current = $this->context->require()->sessionId;

        return array_map(static fn (UserSession $s): array => [
            'id' => $s->id,
            'deviceName' => $s->device_name,
            'ip' => $s->ip,
            'lastSeenAt' => Instant::toJson($s->last_seen_at),
            'current' => $s->id === $current,
        ], $this->auth->mySessions());
    }

    public function revoke(string $id): Response
    {
        $this->auth->revokeSession(strtolower($id));

        return response()->noContent();
    }
}
