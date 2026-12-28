<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\RunMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Route middleware `run-mode:stage[,beta]` for operations that exist only in some modes
 * (ADR-0024). In any other mode the route answers exactly like a route that does not exist,
 * so a production server does not reveal what the demonstration modes offer.
 */
final readonly class RequireRunMode
{
    public function __construct(private RunMode $mode) {}

    public function handle(Request $request, Closure $next, string ...$modes): Response
    {
        $allowed = array_map(RunMode::of(...), $modes);
        if (! in_array($this->mode, $allowed, true)) {
            // The message of the router for a missing route, so the 404 body is the same too.
            throw new NotFoundHttpException("The route {$request->path()} could not be found.");
        }

        return $next($request);
    }
}
