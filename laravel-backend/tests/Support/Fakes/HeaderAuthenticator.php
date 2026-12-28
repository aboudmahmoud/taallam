<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\RequestContext;
use Illuminate\Http\Request;

/**
 * Test stand-in for the JWT authenticator (P03): `X-Test-Tenant`, `X-Test-User` and
 * `X-Test-Permissions` (comma separated) become the context.
 */
final class HeaderAuthenticator implements RequestAuthenticator
{
    public function authenticate(Request $request, string $requestId, string $locale): ?RequestContext
    {
        $user = $request->headers->get('X-Test-User');
        if (! is_string($user) || $user === '') {
            return null;
        }

        $permissions = array_values(array_filter(explode(',', (string) $request->headers->get('X-Test-Permissions', ''))));

        return new RequestContext(
            tenantId: $request->headers->get('X-Test-Tenant'),
            userId: $user,
            permissions: $permissions,
            scope: AccessScope::tenant(),
            locale: $locale,
            requestId: $requestId,
        );
    }
}
