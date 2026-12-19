<?php

declare(strict_types=1);

namespace App\Modules\Nursery;

use App\Modules\Files\Api\FileAccessResolver;
use App\Modules\Nursery\Console\SendNurseryReports;
use App\Modules\Nursery\Reports\NurseryPhotoAccess;
use App\Modules\Tenancy\Api\InstitutionSeeder;
use Illuminate\Support\ServiceProvider;

/** Nursery mode (Kotlin module `nursery`, M31): daily reports, incidents, milestones and verified pickups. */
final class NurseryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([NurseryPhotoAccess::class], FileAccessResolver::TAG);
        $this->app->tag([NurserySeeder::class], InstitutionSeeder::TAG);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SendNurseryReports::class]);
        }
    }
}
