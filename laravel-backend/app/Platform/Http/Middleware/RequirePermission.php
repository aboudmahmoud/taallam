<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Problems\AccessDeniedProblem;
use App\Platform\Security\PermissionMatcher;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `perm:{permission}` (Kotlin `@RequiresPermission` + `PermissionInterceptor`,
 * 05 §4): the value of the operation's `x-permission`.
 *
 *  - `public`: anyone;
 *  - `authenticated`: any signed-in user;
 *  - otherwise one of the caller's permissions must match ({@see PermissionMatcher}: `*` covers
 *    everything but `platform:*`).
 *
 * A refusal is {@see AccessDeniedProblem}: 401 without a user, 403 `forbidden` with one.
 */
final readonly class RequirePermission
{
    public const string PUBLIC = 'public';

    public const string AUTHENTICATED = 'authenticated';

    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next, string $permission): Response
    {
        if ($permission !== self::PUBLIC) {
            $context = $this->context->current();
            if ($context?->userId === null) {
                throw new AccessDeniedProblem($permission);
            }
            if ($permission !== self::AUTHENTICATED && ! PermissionMatcher::anyMatches($context->permissions, $permission)) {
                throw new AccessDeniedProblem($permission);
            }
        }

        return $next($request);
    }
}
