<?php

declare(strict_types=1);

use App\Platform\Modules\ModuleLoader;
use App\Platform\Modules\ModuleRegistry;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Tests\Support\OpenApiContract;

/*
| Route parity (05 §"Route parity", P00-T05): every operation of the Kotlin backend
| (05 Appendix A, copied to fixtures/expected-operations.json) must be registered here.
|
| A module's operations are skipped until the module has a routes/api/{owner}.php file;
| from then on every operation it owns must exist, guarded by the perm: middleware of its
| x-permission (and the feature: middleware of its x-feature, before it).
*/

/**
 * Operations of a ported owner that arrive in a later phase, with the reason. Keep short:
 * every entry is a known gap of the contract.
 */
const PENDING_OPERATIONS = [
    'GET /api/v1/cashier-shifts' => 'P06 finance, later task',
    'POST /api/v1/cashier-shifts' => 'P06 finance, later task',
    'POST /api/v1/cashier-shifts/{id}/close' => 'P06 finance, later task',
    'GET /api/v1/exchange-rates' => 'P06 finance, later task',
    'POST /api/v1/exchange-rates' => 'P06 finance, later task',
    'GET /api/v1/expense-categories' => 'P06 finance, later task',
    'POST /api/v1/expense-categories' => 'P06 finance, later task',
    'GET /api/v1/expenses' => 'P06 finance, later task',
    'POST /api/v1/expenses' => 'P06 finance, later task',
    'POST /api/v1/expenses/{id}/review' => 'P06 finance, later task',
    'GET /api/v1/finance/reports/{report}' => 'P06 finance, later task',
    'GET /api/v1/payment-gateways' => 'P06 finance, later task',
    'GET /api/v1/payment-reversals' => 'P06 finance, later task',
    'POST /api/v1/payment-reversals/{id}/review' => 'P06 finance, later task',
    'GET /api/v1/payments' => 'P06 finance, later task',
    'POST /api/v1/payments' => 'P06 finance, later task',
    'POST /api/v1/payments/online' => 'P06 finance, later task',
    'POST /api/v1/payments/webhooks/{gateway}' => 'P06 finance, later task',
    'POST /api/v1/payments/{id}/reversals' => 'P06 finance, later task',
    'GET /api/v1/payroll-runs' => 'P06 finance, later task',
    'POST /api/v1/payroll-runs' => 'P06 finance, later task',
    'POST /api/v1/payroll-runs/{id}/workflow' => 'P06 finance, later task',
    'POST /api/v1/receipt-blocks' => 'P06 finance, later task',
    'GET /api/v1/receipts/{id}' => 'P06 finance, later task',
    'POST /api/v1/receipts/{id}/send' => 'P06 finance, later task',
];

/**
 * @return list<array{owner: string, module: string, method: string, path: string, permission: string, feature: ?string, operationId: ?string}>
 */
function expectedOperations(): array
{
    /** @var array{count: int, operations: list<array{owner: string, module: string, method: string, path: string, permission: string, feature: ?string, operationId: ?string}>} $fixture */
    $fixture = json_decode((string) file_get_contents(__DIR__.'/fixtures/expected-operations.json'), true, flags: JSON_THROW_ON_ERROR);

    return $fixture['operations'];
}

/** `/api/v1/classes/{classId}` and `api/v1/classes/{id}` compare equal. */
function normalizedPath(string $path): string
{
    return '/'.ltrim((string) preg_replace('/\{[^}]+\}/', '{}', $path), '/');
}

it('lists the 477 expected operations', function (): void {
    $operations = expectedOperations();
    $keys = array_map(fn (array $op): string => $op['method'].' '.$op['path'], $operations);

    expect($operations)->toHaveCount(477)
        ->and(array_unique($keys))->toHaveCount(477);
});

it('assigns every expected operation to a known module', function (): void {
    $owners = array_unique(array_column(expectedOperations(), 'owner'));

    expect(array_diff($owners, ['platform', ...ModuleRegistry::keys()]))->toBe([]);
});

it('covers every OpenAPI operation; only the file content endpoints are outside the spec', function (): void {
    $spec = array_map(fn (array $op): string => $op['method'].' '.$op['path'], OpenApiContract::operations());
    $expected = array_map(fn (array $op): string => $op['method'].' '.$op['path'], expectedOperations());

    expect(array_values(array_diff($spec, $expected)))->toBe([])
        ->and(array_values(array_diff($expected, $spec)))->toBe([
            'GET /api/v1/files/{id}/content',
            'PUT /api/v1/files/{id}/content',
        ]);
});

$dataset = [];
foreach (expectedOperations() as $op) {
    $dataset[$op['method'].' '.$op['path']] = [$op];
}

it('registers the operation', function (array $op): void {
    if (! array_key_exists($op['owner'], resolve(ModuleLoader::class)->routeFiles())) {
        $this->markTestSkipped("module {$op['owner']} is not ported yet");
    }
    if (isset(PENDING_OPERATIONS[$op['method'].' '.$op['path']])) {
        $this->markTestSkipped('pending: '.PENDING_OPERATIONS[$op['method'].' '.$op['path']]);
    }

    $route = collect(Route::getRoutes()->getRoutes())->first(
        fn (RegisteredRoute $route): bool => in_array($op['method'], $route->methods(), true)
            && normalizedPath($route->uri()) === normalizedPath($op['path']),
    );

    expect($route)->not->toBeNull("{$op['method']} {$op['path']} ({$op['operationId']}) is not registered");

    // The x-permission of the operation is its perm: middleware, and its x-feature (checked first) its feature: middleware.
    $middleware = array_values(array_filter($route->gatherMiddleware(), is_string(...)));
    $guards = array_values(array_filter($middleware, fn (string $m): bool => str_starts_with($m, 'perm:') || str_starts_with($m, 'feature:')));
    $expected = [...($op['feature'] === null ? [] : ['feature:'.$op['feature']]), 'perm:'.$op['permission']];
    expect($guards)->toBe($expected, "{$op['method']} {$op['path']} must be guarded by ".implode(', ', $expected));
})->with($dataset);
