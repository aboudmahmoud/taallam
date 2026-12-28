<?php

declare(strict_types=1);

use App\Platform\Modules\ModuleRegistry;
use App\Platform\Tenancy\CallerGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
| Architecture rules of laravel-rebuild-plan/03 §3 and §4.6 (P00-T04).
|
| 1. A module reaches another module only through its public API: the class
|    App\Modules\X\XApi and the types of the namespace App\Modules\X\Api (DTOs, enums and
|    the ports other modules implement), mirroring the Kotlin `XApi` interfaces, the
|    `@NamedInterface` types and the Spring Modulith ArchitectureTest.
| 2. Modules do not use the DB facade: tenant-owned tables are read through Eloquent models
|    with the tenant scope or through the platform's TenantDB (03 §5.1 L3).
| 3. Modules do not use the Cache facade or helper: cache keys must be tenant-prefixed by the
|    platform's TenantCache (03 §4.6).
| 4. The platform never depends on a module.
*/

/**
 * Public API of a module, e.g. App\Modules\Addons\Transport\TransportApi and the namespace
 * App\Modules\Addons\Transport\Api.
 *
 * @return list<string>
 */
function moduleApi(string $namespace): array
{
    $parts = explode('\\', $namespace);

    return [$namespace.'\\'.end($parts).'Api', $namespace.'\\Api'];
}

foreach (ModuleRegistry::keys() as $module) {
    $others = array_values(array_map(
        ModuleRegistry::namespaceOf(...),
        array_filter(ModuleRegistry::keys(), fn (string $key): bool => $key !== $module),
    ));

    arch("module {$module} uses other modules only through their Api class")
        ->expect(ModuleRegistry::namespaceOf($module))
        ->not->toUse($others)
        ->ignoring(array_merge(...array_map(moduleApi(...), $others)));
}

arch('modules do not use the DB facade')
    ->expect('App\Modules')
    ->not->toUse([DB::class, 'DB']);

arch('modules do not use the Cache facade or helper')
    ->expect('App\Modules')
    ->not->toUse([Cache::class, 'Cache', 'cache']);

arch('the platform does not depend on modules')
    ->expect('App\Platform')
    ->not->toUse('App\Modules');

// CallerGuard reads the call stack on purpose to find who asks for elevated access.
arch('no debugging calls are left in')
    ->preset()->php()->ignoring(CallerGuard::class);
