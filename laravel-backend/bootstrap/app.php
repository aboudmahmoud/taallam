<?php

declare(strict_types=1);

use App\Demo\Console\SeedDemo;
use App\Platform\Http\Middleware\AuditSupportRequests;
use App\Platform\Http\Middleware\Idempotency;
use App\Platform\Http\Middleware\ParseIfMatch;
use App\Platform\Http\Middleware\RejectMalformedJson;
use App\Platform\Http\Middleware\RequireFeature;
use App\Platform\Http\Middleware\RequireIdempotencyKey;
use App\Platform\Http\Middleware\RequirePermission;
use App\Platform\Http\Middleware\RequireRunMode;
use App\Platform\Http\Middleware\SecurityHeaders;
use App\Platform\Http\Problems\ProblemException;
use App\Platform\Http\Problems\ProblemRenderer;
use App\Platform\Tenancy\Middleware\ResolveTenantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // No global prefix: module routes are mounted under /api/v1 by ModuleServiceProvider,
        // root-level routes (/.well-known/jwks.json) live in routes/api.php.
        apiPrefix: '',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Global, so that the context (and the request id) also exist for 404/405 responses.
        $middleware->prepend(ResolveTenantContext::class);
        $middleware->append(RejectMalformedJson::class);
        // Global like the Kotlin filter: any unsafe request with Idempotency-Key, tenant and user.
        $middleware->append(Idempotency::class);
        // Requests under support access go to the institution's audit log, refusals included (R33.3).
        $middleware->append(AuditSupportRequests::class);
        // The headers Spring Security added to every Kotlin response.
        $middleware->append(SecurityHeaders::class);
        // Bodies reach the handlers as sent, as in Kotlin: no trimming, and "" stays "" (a password may begin with a space).
        $middleware->remove([TrimStrings::class, ConvertEmptyStringsToNull::class]);
        $middleware->alias([
            'idempotency.required' => RequireIdempotencyKey::class,
            'if-match' => ParseIfMatch::class,
            'run-mode' => RequireRunMode::class,
            'perm' => RequirePermission::class,
            'feature' => RequireFeature::class,
        ]);
    })
    ->withCommands([SeedDemo::class])
    ->withExceptions(function (Exceptions $exceptions): void {
        // API-only application: every error is an application/problem+json body (05 §5).
        $exceptions->shouldRenderJsonWhen(fn (): bool => true);
        $exceptions->dontReport([ProblemException::class]);
        $exceptions->render(fn (Throwable $e, Request $request) => resolve(ProblemRenderer::class)->render($e, $request));
    })->create();
