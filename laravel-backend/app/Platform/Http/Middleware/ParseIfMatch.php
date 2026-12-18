<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\Versioning\Versioning;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `if-match` for the operations that declare the header (05 §7): parses it
 * once (malformed → 400 `invalid-request` before any work) and keeps the expected version
 * on the request for {@see Versioning::expected()}. The header stays optional.
 */
final class ParseIfMatch
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(Versioning::ATTRIBUTE, Versioning::parse($request->headers->get(Versioning::HEADER)));

        return $next($request);
    }
}
