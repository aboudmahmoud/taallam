<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Modules\ModuleLoader;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Loads each module's routes (under `/api/v1`) and migrations.
 */
final class ModuleServiceProvider extends ServiceProvider
{
    public const string API_PREFIX = 'api/v1';

    public function register(): void
    {
        $this->app->singleton(ModuleLoader::class, fn (): ModuleLoader => new ModuleLoader(
            $this->app->basePath('routes/api'),
            $this->app->databasePath('migrations'),
        ));
    }

    public function boot(ModuleLoader $loader): void
    {
        $this->loadMigrationsFrom($loader->migrationPaths());

        if ($this->app->routesAreCached()) {
            return;
        }

        foreach ($loader->routeFiles() as $file) {
            Route::middleware('api')->prefix(self::API_PREFIX)->group($file);
        }
    }
}
