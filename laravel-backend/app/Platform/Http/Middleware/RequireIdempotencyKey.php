<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Problems\DomainProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `idempotency.required` for the 9 operations whose contract requires the
 * header (05 §7): without it → 422 `idempotency-key-required`, as the Kotlin services do.
 * Storage and replay are done by the global {@see Idempotency} middleware.
 */
final class RequireIdempotencyKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(Idempotency::HEADER);
        if ($key === null || trim($key) === '') {
            throw new DomainProblem('idempotency-key-required', 'Send an Idempotency-Key header');
        }

        return $next($request);
    }
}
