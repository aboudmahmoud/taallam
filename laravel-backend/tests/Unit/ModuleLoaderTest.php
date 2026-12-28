<?php

declare(strict_types=1);

use App\Platform\Modules\ModuleLoader;
use App\Platform\Modules\ModuleRegistry;

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/module-loader-'.bin2hex(random_bytes(4));
    mkdir($this->root.'/routes', 0777, true);
    mkdir($this->root.'/migrations/finance', 0777, true);
    mkdir($this->root.'/migrations/platform', 0777, true);
    mkdir($this->root.'/migrations/not-a-module', 0777, true);
    touch($this->root.'/routes/finance.php');
    touch($this->root.'/routes/addons-hr.php');
    touch($this->root.'/routes/unknown.php');
    touch($this->root.'/routes/platform.php');
});

afterEach(function (): void {
    exec('rm -rf '.escapeshellarg($this->root));
});

it('finds only route files of the platform and registered modules', function (): void {
    $loader = new ModuleLoader($this->root.'/routes', $this->root.'/migrations');

    expect(str_replace('\\', '/', $loader->routeFiles()))->toBe([
        'platform' => str_replace('\\', '/', $this->root).'/routes/platform.php',
        'finance' => str_replace('\\', '/', $this->root).'/routes/finance.php',
        'addons-hr' => str_replace('\\', '/', $this->root).'/routes/addons-hr.php',
    ]);
});

it('lists platform migrations first, then registered modules', function (): void {
    $loader = new ModuleLoader($this->root.'/routes', $this->root.'/migrations');

    expect(str_replace('\\', '/', $loader->migrationPaths()))->toBe([
        str_replace('\\', '/', $this->root).'/migrations/platform',
        str_replace('\\', '/', $this->root).'/migrations/finance',
    ]);
});

it('has a folder under app/Modules for every registered module', function (string $key): void {
    $dir = dirname(__DIR__, 2).'/app/Modules/'.ModuleRegistry::MODULES[$key];

    expect(is_dir($dir))->toBeTrue()
        ->and(ModuleRegistry::namespaceOf($key))->toStartWith('App\\Modules\\');
})->with(ModuleRegistry::keys());
