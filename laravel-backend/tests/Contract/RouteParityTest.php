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
| from then on every operation it owns must exist. When the permission and feature
| middleware land (P01), this test also asserts them per operation.
*/

/**
 * Operations of a ported owner that arrive in a later phase, with the reason. Keep short:
 * every entry is a known gap of the contract.
 */
const PENDING_OPERATIONS = [
    'POST /api/v1/sync/ops' => 'offline sync contract, P05',
    'GET /api/v1/sync/{collection}' => 'offline sync contract, P05',
    'POST /api/v1/auth/context' => 'identity, P03-T07',
    'POST /api/v1/auth/logout' => 'identity, P03-T02',
    'GET /api/v1/auth/me' => 'identity, P03-T02',
    'POST /api/v1/auth/mfa/totp' => 'identity, P03-T04',
    'POST /api/v1/auth/mfa/totp/verify' => 'identity, P03-T04',
    'POST /api/v1/auth/otp/request' => 'identity, P03-T03',
    'POST /api/v1/auth/password/change' => 'identity, P03-T02',
    'POST /api/v1/auth/phone/accounts' => 'identity, P03-T05',
    'POST /api/v1/auth/phone/request' => 'identity, P03-T05',
    'GET /api/v1/auth/sessions' => 'identity, P03-T07',
    'DELETE /api/v1/auth/sessions/{id}' => 'identity, P03-T07',
    'POST /api/v1/auth/token' => 'identity, P03-T02',
    'GET /api/v1/consents' => 'identity, P03-T07',
    'POST /api/v1/consents' => 'identity, P03-T07',
    'POST /api/v1/consents/{id}/revoke' => 'identity, P03-T07',
    'GET /api/v1/permissions' => 'identity, P03-T06',
    'DELETE /api/v1/role-assignments/{id}' => 'identity, P03-T06',
    'GET /api/v1/roles' => 'identity, P03-T06',
    'POST /api/v1/roles' => 'identity, P03-T06',
    'DELETE /api/v1/roles/{id}' => 'identity, P03-T06',
    'PUT /api/v1/roles/{id}' => 'identity, P03-T06',
    'GET /api/v1/users' => 'identity, P03-T06',
    'POST /api/v1/users' => 'identity, P03-T06',
    'GET /api/v1/users/{id}' => 'identity, P03-T06',
    'PATCH /api/v1/users/{id}' => 'identity, P03-T06',
    'GET /api/v1/users/{id}/role-assignments' => 'identity, P03-T06',
    'POST /api/v1/users/{id}/role-assignments' => 'identity, P03-T06',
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
    // TODO(P01): assert the RequirePermission ({$op['permission']}) and RequireFeature middleware.
})->with($dataset);
