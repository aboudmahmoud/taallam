<?php

declare(strict_types=1);

namespace App\Modules\Backoffice;

use App\Modules\Analytics\Api\PlatformFigures;
use App\Modules\Backoffice\Console\BootstrapPlatform;
use App\Modules\Backoffice\Console\MeterPlatform;
use App\Modules\Backoffice\Onboarding\InstitutionSeeding;
use App\Modules\Backoffice\Onboarding\InstitutionTemplates;
use App\Modules\Backoffice\Onboarding\OnboardingService;
use App\Modules\Backoffice\Plans\PlatformMetering;
use App\Modules\Backoffice\Support\SupportAccessService;
use App\Modules\Identity\Api\SupportAccessResolver;
use App\Modules\Tenancy\Api\InstitutionSeeder;
use App\Modules\Tenancy\Api\UsageMeter;
use Illuminate\Support\ServiceProvider;

/** The platform console (Kotlin module `backoffice`, M33): onboarding, plans, metering, billing and support access. */
final class BackofficeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(InstitutionTemplates::class);
        $this->app->bind(PlatformFigures::class, OnboardingService::class);
        $this->app->scoped(SupportAccessResolver::class, SupportAccessService::class);
        $this->app->when(InstitutionSeeding::class)->needs('$seeders')->giveTagged(InstitutionSeeder::TAG);
        $this->app->when(PlatformMetering::class)->needs('$meters')->giveTagged(UsageMeter::TAG);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([MeterPlatform::class, BootstrapPlatform::class]);
        }
    }
}
