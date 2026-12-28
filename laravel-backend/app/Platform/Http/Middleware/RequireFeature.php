<?php

declare(strict_types=1);

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Problems\FeatureDisabledProblem;
use App\Platform\Tenancy\Contracts\FeatureFlags;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `feature:{key}` (Kotlin `@RequiresFeature`): 404 `feature-disabled` when the
 * tenant has the feature off. Checked before the permission, as in the Kotlin interceptor, so it
 * is listed before `perm:` on a route.
 */
final readonly class RequireFeature
{
    public function __construct(private FeatureFlags $flags) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! $this->flags->isEnabled($feature)) {
            throw new FeatureDisabledProblem($feature);
        }

        return $next($request);
    }
}
