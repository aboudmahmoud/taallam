<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Tests\Support\OpenApiContract;

const SAMPLE_JOB_ID = '0190a4c2-6f1e-7cc0-8a7e-2f6b9c1d3e4f';

it('loads the contract with its 475 operations', function (): void {
    $operations = OpenApiContract::operations();

    expect(OpenApiContract::spec()->openapi)->toStartWith('3.')
        ->and($operations)->toHaveCount(475)
        ->and(array_column($operations, 'operationId'))->toContain('getJob', 'getJwks');
});

it('resolves concrete URIs to their operation', function (): void {
    expect(OpenApiContract::operationFor('GET', '/api/v1/jobs/'.SAMPLE_JOB_ID.'?x=1')->path())->toBe('/api/v1/jobs/{id}')
        ->and(OpenApiContract::operationFor('get', '/.well-known/jwks.json')->path())->toBe('/.well-known/jwks.json');
});

it('accepts a response that matches the contract', function (): void {
    $response = new JsonResponse(['id' => SAMPLE_JOB_ID, 'kind' => 'import', 'status' => 'RUNNING', 'progress' => 40]);

    OpenApiContract::assertResponseMatches('GET', '/api/v1/jobs/'.SAMPLE_JOB_ID, $response);
})->throwsNoExceptions();

it('rejects a response that breaks the contract', function (): void {
    $response = new JsonResponse(['id' => SAMPLE_JOB_ID, 'status' => 'BOGUS', 'progress' => 140]);

    OpenApiContract::assertResponseMatches('GET', '/api/v1/jobs/'.SAMPLE_JOB_ID, $response);
})->throws(AssertionFailedError::class, 'does not match the OpenAPI contract');

it('fails for a path that is not in the contract', function (): void {
    OpenApiContract::operationFor('GET', '/api/v1/not-in-the-contract');
})->throws(AssertionFailedError::class, 'No OpenAPI operation');

it('validates responses of the application through the test case helper', function (): void {
    Route::get('/api/v1/jobs/{id}', fn (string $id): array => ['id' => $id, 'kind' => 'export', 'status' => 'SUCCEEDED', 'progress' => 100]);

    $this->assertMatchesOpenApi($this->getJson('/api/v1/jobs/'.SAMPLE_JOB_ID)->assertOk());
});
