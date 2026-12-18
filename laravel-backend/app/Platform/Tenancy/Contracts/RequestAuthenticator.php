<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Contracts;

use App\Platform\Tenancy\RequestContext;
use Illuminate\Http\Request;

/**
 * Turns the credentials of a request (the ES256 access token, P03) into a context with tenant,
 * user, session, permissions and scope (Kotlin `ContextPopulatingFilter` + `ContextResolver`).
 *
 * Returns null for an anonymous request. Throws an UnauthenticatedProblem for a revoked session or
 * an invalid token. The identity module binds the real implementation.
 */
interface RequestAuthenticator
{
    public function authenticate(Request $request, string $requestId, string $locale): ?RequestContext;
}
