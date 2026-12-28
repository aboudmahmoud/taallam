<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Api\SupportAccessResolver;
use App\Modules\Identity\Tokens\TokenService;
use App\Platform\Http\Problems\UnauthenticatedProblem;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\Request;

/**
 * Bearer authentication (Spring resource server + Kotlin `ContextPopulatingFilter`):
 *
 *  - no `Authorization: Bearer` header → anonymous (null);
 *  - a bearer token that does not verify (signature, issuer, expiry) → 401, on any endpoint, as
 *    Spring rejects it before the handler;
 *  - a valid token with `tid` → permissions and scope resolved now, in that tenant: from the
 *    support session (`ssid`) or from the session and role assignment (`sid`, `ctx`); nothing
 *    resolved (session revoked, user disabled, assignment withdrawn) → 401.
 *
 * Allow-listed in `tenancy.system_callers`: it resolves inside the token's tenant before the
 * request context exists.
 */
final readonly class IdentityAuthenticator implements RequestAuthenticator
{
    public function __construct(
        private TokenService $tokens,
        private ContextResolver $resolver,
        private SupportAccessResolver $supportAccess,
        private TenantContext $context,
    ) {}

    public function authenticate(Request $request, string $requestId, string $locale): ?RequestContext
    {
        $header = $request->headers->get('Authorization');
        if (! is_string($header) || preg_match('/^Bearer\s+(\S+)\s*$/i', $header, $match) !== 1) {
            return null;
        }

        $claims = $this->tokens->verify($match[1]) ?? throw new UnauthenticatedProblem('unauthenticated', 'Authentication required');

        $resolved = null;
        if ($claims->tenantId !== null) {
            $tenantId = $claims->tenantId;
            $resolved = $this->context->runWith(new RequestContext(tenantId: $tenantId, locale: $locale, requestId: $requestId), function () use ($claims, $tenantId): ?ResolvedContext {
                if ($claims->supportSessionId !== null) {
                    $permissions = $this->supportAccess->permissions($tenantId, $claims->supportSessionId, $claims->userId);

                    return $permissions === null ? null : new ResolvedContext($permissions, AccessScope::tenant());
                }

                return $this->resolver->load($claims->userId, $claims->assignmentId, $claims->sessionId);
            });
            // Session revoked or assignment withdrawn: treat as unauthenticated.
            if ($resolved === null) {
                throw new UnauthenticatedProblem('unauthenticated', 'Authentication required');
            }
        }

        return new RequestContext(
            tenantId: $claims->tenantId,
            userId: $claims->userId,
            assignmentId: $claims->assignmentId,
            sessionId: $claims->sessionId,
            permissions: $resolved->permissions ?? [],
            scope: $resolved->scope ?? AccessScope::none(),
            locale: $locale,
            requestId: $requestId,
            supportSessionId: $claims->supportSessionId,
        );
    }
}
