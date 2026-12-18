<?php

declare(strict_types=1);

use App\Platform\Tenancy\Middleware\ResolveTenantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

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
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API-only application: every error is rendered as JSON (problem+json arrives in P01).
        $exceptions->shouldRenderJsonWhen(fn (): bool => true);
    })->create();
