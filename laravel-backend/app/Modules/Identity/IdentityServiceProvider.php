<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Api\NoScopeData;
use App\Modules\Identity\Api\ScopeDataProvider;
use App\Modules\Identity\Api\SupportAccessResolver;
use App\Modules\Identity\Auth\IdentityAuthenticator;
use App\Modules\Identity\Auth\NoSupportAccess;
use App\Modules\Identity\Console\GenerateJwk;
use App\Modules\Identity\Consumers\TenantProvisioning;
use App\Modules\Identity\Tokens\TokenService;
use App\Modules\Identity\Usage\IdentityUsage;
use App\Modules\Tenancy\Api\UsageMeter;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\RunMode;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use Illuminate\Support\ServiceProvider;

/** Wires the identity module (Kotlin `IdentityConfig`). */
final class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([IdentityUsage::class], UsageMeter::TAG);
        $this->app->singleton(TokenService::class, fn (): TokenService => TokenService::fromConfig($this->app->make(RunMode::class)));
        $this->app->scoped(RequestAuthenticator::class, IdentityAuthenticator::class);
        $this->app->singletonIf(ScopeDataProvider::class, NoScopeData::class);
        $this->app->singletonIf(SupportAccessResolver::class, NoSupportAccess::class);
    }

    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(TenantProvisioning::class);

        // As Kotlin, a production server does not serve without its signing key. Console runs
        // only fail when they issue or verify a token.
        if (! $this->app->runningInConsole()) {
            $this->app->make(TokenService::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateJwk::class]);
        }
    }
}
