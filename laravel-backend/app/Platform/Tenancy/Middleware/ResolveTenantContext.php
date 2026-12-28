<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Middleware;

use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\Contracts\TenantCodeResolver;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware: builds the request context and clears it afterwards (03 §4.1 step 3).
 *
 *  1. clears any context left over (FPM worker reuse, Octane, tests);
 *  2. request id: `X-Request-Id` (≤ 64 chars) or a new UUID, echoed in the response;
 *  3. locale from `Accept-Language` (`en…` → en, otherwise ar);
 *  4. authenticated request → context from the {@see RequestAuthenticator};
 *     anonymous request → tenant from `X-Tenant-Code` if it resolves, else no tenant;
 *  5. clears the context when the request ends (and again in terminate()).
 */
final readonly class ResolveTenantContext
{
    public function __construct(
        private TenantContext $context,
        private RequestAuthenticator $authenticator,
        private TenantCodeResolver $tenantCodes,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();

        $header = $request->headers->get('X-Request-Id');
        $requestId = is_string($header) && trim($header) !== '' ? mb_substr($header, 0, 64) : (string) Str::uuid();
        // Also kept on the request, so a problem rendered after the context is gone still carries it.
        $request->attributes->set('requestId', $requestId);
        $language = strtolower((string) $request->headers->get('Accept-Language', ''));
        $locale = str_starts_with($language, 'en') ? 'en' : 'ar';
        app()->setLocale($locale);

        $context = $this->authenticator->authenticate($request, $requestId, $locale)
            ?? new RequestContext(
                tenantId: $this->anonymousTenant($request),
                locale: $locale,
                requestId: $requestId,
            );

        $this->context->set($context);
        Log::withContext(array_filter([
            'request_id' => $requestId,
            'tenant_id' => $context->tenantId,
            'user_id' => $context->userId,
        ]));

        try {
            $response = $next($request);
        } finally {
            $this->context->clear();
        }

        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }

    public function terminate(): void
    {
        $this->context->clear();
    }

    private function anonymousTenant(Request $request): ?string
    {
        $code = $request->headers->get('X-Tenant-Code');

        return is_string($code) && $code !== '' ? $this->tenantCodes->tenantIdFor($code) : null;
    }
}
