<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Platform\Tenancy\Contracts\TenantCodeResolver;
use Illuminate\Support\ServiceProvider;

/** Wires the tenancy module. */
final class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenancyApi::class);
        $this->app->scoped(TenantCodeResolver::class, fn (): TenancyApi => $this->app->make(TenancyApi::class));
    }
}
