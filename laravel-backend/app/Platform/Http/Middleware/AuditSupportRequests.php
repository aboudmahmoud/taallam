<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\Audit\AuditTrail;
use App\Platform\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global middleware (Kotlin `SupportRequestAudit`, R33.3): every request made under support access is written to the
 * institution's audit log, reads included and refusals too (the permission check runs inside it). It records the path,
 * not the query: a search may contain a child's name.
 */
final readonly class AuditSupportRequests
{
    public function __construct(private TenantContext $context, private AuditTrail $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $session = $this->context->current()?->supportSessionId;
        if ($session !== null && str_starts_with($request->getPathInfo(), '/api/')) {
            $this->audit->record('support-access.request-made', 'SupportSession', $session, after: [
                'method' => $request->getMethod(), 'path' => mb_substr($request->getPathInfo(), 0, 300), 'status' => $response->getStatusCode(),
            ]);
        }

        return $response;
    }
}
