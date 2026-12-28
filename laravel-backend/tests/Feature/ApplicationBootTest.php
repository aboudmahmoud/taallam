<?php

declare(strict_types=1);

use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\File;

it('boots and answers the health check', function (): void {
    $this->get('/up')->assertOk();
});

it('registers the module service provider', function (): void {
    expect(app()->getProviders(ModuleServiceProvider::class))->not->toBeEmpty();
});

it('renders unknown routes as problem+json', function (): void {
    $this->get('/api/v1/does-not-exist')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json');
});

it('mounts module routes under /api/v1', function (): void {
    // A module file that later phases fill in: keep its real routes and put them back afterwards.
    $file = base_path('routes/api/finance.php');
    $original = is_file($file) ? (string) file_get_contents($file) : null;
    file_put_contents($file, "<?php\nIlluminate\\Support\\Facades\\Route::get('ping-test', fn () => ['ok' => true]);\n");

    try {
        $this->refreshApplication();
        $this->get('/api/v1/ping-test')->assertOk()->assertExactJson(['ok' => true]);
    } finally {
        $original === null ? File::delete($file) : file_put_contents($file, $original);
        $this->refreshApplication();
    }
});
