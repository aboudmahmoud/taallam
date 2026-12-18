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
    $file = base_path('routes/api/finance.php');
    file_put_contents($file, "<?php\nIlluminate\\Support\\Facades\\Route::get('ping-test', fn () => ['ok' => true]);\n");

    try {
        $this->refreshApplication();
        $this->get('/api/v1/ping-test')->assertOk()->assertExactJson(['ok' => true]);
    } finally {
        File::delete($file);
    }
});
