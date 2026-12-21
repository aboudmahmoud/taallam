<?php

declare(strict_types=1);

namespace App\Modules\Identity;

use App\Modules\Identity\Api\NoScopeData;
use App\Modules\Identity\Api\ScopeDataProvider;
use App\Modules\Identity\Api\SupportAccessResolver;
use App\Modules\Identity\Auth\IdentityAuthenticator;
use App\Modules\Identity\Auth\NoSupportAccess;
use App\Modules\Identity\Console\EnsurePlatformOperator;
use App\Modules\Identity\Console\GenerateJwk;
use App\Modules\Identity\Console\SetPassword;
use App\Modules\Identity\Consumers\TenantProvisioning;
use App\Modules\Identity\Tokens\TokenService;
use App\Modules\Identity\Usage\IdentityUsage;
use App\Modules\Tenancy\Api\UsageMeter;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\RunMode;
use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        // A phone code costs an SMS: one address may ask for a few a minute (the contract's 429 with Retry-After). Not in beta.
        RateLimiter::for('otp-requests', static function (Request $request): Limit {
            $perMinute = (int) config('taallam.security.otp_requests_per_minute', 0);

            return $perMinute <= 0 || RunMode::current() === RunMode::Beta ? Limit::none() : Limit::perMinute($perMinute)->by((string) $request->ip());
        });
        $consumers->register(TenantProvisioning::class);

        // As Kotlin, a production server does not serve without its signing key. Console runs
        // only fail when they issue or verify a token.
        if (! $this->app->runningInConsole()) {
            $this->app->make(TokenService::class);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([GenerateJwk::class, SetPassword::class, EnsurePlatformOperator::class]);
        }
    }
}
