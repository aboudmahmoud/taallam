<?php

declare(strict_types=1);

namespace App\Platform\Security;

use App\Platform\Http\Problems\AccessDeniedProblem;
use App\Platform\Tenancy\TenantContext;

/** Checks inside an operation, beyond its `perm:` middleware (Kotlin `Authz`). */
final class Authz
{
    public static function require(string $permission): void
    {
        if (! self::has($permission)) {
            throw new AccessDeniedProblem($permission);
        }
    }

    public static function has(string $permission): bool
    {
        $context = resolve(TenantContext::class)->current();

        return $context !== null && PermissionMatcher::anyMatches($context->permissions, $permission);
    }
}
