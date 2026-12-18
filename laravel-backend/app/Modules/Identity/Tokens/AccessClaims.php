<?php

declare(strict_types=1);

namespace App\Modules\Identity\Tokens;

/**
 * The claims of a verified access token that build the request context: `sub`, `tid`, `ctx`
 * (role assignment), `sid` (session), `ssid` (support session) and `amr`.
 */
final readonly class AccessClaims
{
    /** @param list<string> $amr */
    public function __construct(
        public string $userId,
        public ?string $tenantId,
        public ?string $assignmentId,
        public ?string $sessionId,
        public ?string $supportSessionId,
        public array $amr,
    ) {}
}
