<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Audit\AuditTrail;
use App\Platform\Audit\DatabaseAuditTrail;
use App\Platform\Console\PurgeIdempotencyKeys;
use App\Platform\Console\RelayOutbox;
use App\Platform\Console\ReleaseDelayedEvents;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Queue\RestoreTenantContext;
use App\Platform\Tenancy\AnonymousOnly;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\Contracts\TenantCodeResolver;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the platform kernel (03 §3 app/Platform).
 */
final class PlatformServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a fresh, empty context per request and per queued job (the worker forgets scoped instances).
        $this->app->scoped(TenantContext::class);

        $this->app->scoped(AuditTrail::class, DatabaseAuditTrail::class);

        $this->app->singletonIf(RequestAuthenticator::class, AnonymousOnly::class);
        $this->app->singletonIf(TenantCodeResolver::class, AnonymousOnly::class);
        $this->app->singleton(RestoreTenantContext::class);
        $this->app->singleton(OutboxConsumers::class);
    }

    public function boot(): void
    {
        $this->app->make(RestoreTenantContext::class)->register($this->app->make('events'));

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeIdempotencyKeys::class, RelayOutbox::class, ReleaseDelayedEvents::class]);
        }
    }
}
