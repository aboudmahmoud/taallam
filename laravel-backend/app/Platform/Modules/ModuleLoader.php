<?php

declare(strict_types=1);

namespace App\Platform\Modules;

/**
 * Finds the per-module route files and migration folders that exist on disk.
 *
 * Conventions (03 §3):
 *  - `routes/api/{key}.php`, mounted under `/api/v1` with the `api` middleware group, plus
 *    `routes/api/platform.php` for platform endpoints (jobs, sync);
 *  - `database/migrations/{key}/`, plus `database/migrations/platform/` for platform tables.
 *
 * Laravel's migrator sorts all migration files by file name across every path, so the file
 * name prefix (not the folder order) decides the run order; keep the Flyway order in names.
 */
final readonly class ModuleLoader
{
    public function __construct(
        private string $routesDir,
        private string $migrationsDir,
    ) {}

    /**
     * @return array<string, string> module key => absolute route file path, platform first
     */
    public function routeFiles(): array
    {
        $files = [];
        foreach (['platform', ...ModuleRegistry::keys()] as $key) {
            $file = $this->routesDir.DIRECTORY_SEPARATOR.$key.'.php';
            if (is_file($file)) {
                $files[$key] = $file;
            }
        }

        return $files;
    }

    /**
     * @return list<string> absolute migration folder paths, platform first
     */
    public function migrationPaths(): array
    {
        $paths = [];
        foreach (['platform', ...ModuleRegistry::keys()] as $key) {
            $dir = $this->migrationsDir.DIRECTORY_SEPARATOR.$key;
            if (is_dir($dir)) {
                $paths[] = $dir;
            }
        }

        return $paths;
    }
}
