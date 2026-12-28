<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The response headers Spring Security wrote for the Kotlin API (SecurityConfig `headers {}` and its defaults): an API
 * answer is never framed, sniffed or cached unless its handler says otherwise, and HTTPS is pinned for a year.
 */
final class SecurityHeaders
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;
        $h->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'", false);
        $h->set('X-Content-Type-Options', 'nosniff', false);
        $h->set('X-Frame-Options', 'DENY', false);
        $h->set('X-XSS-Protection', '0', false);
        $h->set('Referrer-Policy', 'no-referrer', false);
        // A handler that chose its own caching (file links, ETags) keeps it; everything else is not stored.
        if (! $h->has('Cache-Control') || $h->get('Cache-Control') === 'no-cache, private') {
            $h->set('Cache-Control', 'no-cache, no-store, max-age=0, must-revalidate');
            $h->set('Pragma', 'no-cache');
            $h->set('Expires', '0');
        }
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000 ; includeSubDomains', false);
        }

        return $response;
    }
}
