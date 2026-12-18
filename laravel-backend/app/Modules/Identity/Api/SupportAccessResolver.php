<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

/**
 * Permissions of a platform operator inside a tenant that consented to support access (R33.3,
 * Kotlin `SupportAccessResolver`), or null when the support session is unknown, expired or
 * revoked. Asked on every request, so revoking consent works at once. The back office binds its
 * own; until then no support token is accepted.
 */
interface SupportAccessResolver
{
    /** @return list<string>|null */
    public function permissions(string $tenantId, string $supportSessionId, string $operatorUserId): ?array;
}
