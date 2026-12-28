<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\Contracts\TenantCodeResolver;
use Illuminate\Http\Request;

/**
 * Defaults until the identity and tenancy modules bind theirs: every request is anonymous and no
 * tenant code resolves, so nothing tenant-owned is reachable (fail-closed).
 */
final class AnonymousOnly implements RequestAuthenticator, TenantCodeResolver
{
    public function authenticate(Request $request, string $requestId, string $locale): ?RequestContext
    {
        return null;
    }

    public function tenantIdFor(string $code): ?string
    {
        return null;
    }
}
