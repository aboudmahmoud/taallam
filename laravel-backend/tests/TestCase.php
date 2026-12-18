<?php

declare(strict_types=1);

namespace Tests;

use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OpenApiContract;

abstract class TestCase extends BaseTestCase
{
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        // Tables of the test fixtures, migrated with the application's own by RefreshDatabase.
        $this->app->make('migrator')->path(__DIR__.'/Fixtures/migrations');
    }

    /**
     * Asserts that a response from the application matches the OpenAPI contract for the
     * request that produced it.
     *
     * @param  TestResponse<Response>  $response
     * @return TestResponse<Response>
     */
    protected function assertMatchesOpenApi(TestResponse $response): TestResponse
    {
        $request = $response->baseRequest;
        OpenApiContract::assertResponseMatches($request->getMethod(), $request->getRequestUri(), $response->baseResponse);

        return $response;
    }

    /** Puts the test itself in a tenant (and optionally as a user). */
    protected function actingInTenant(?string $tenantId, ?string $userId = null): TenantContext
    {
        $context = $this->app->make(TenantContext::class);
        $context->set(new RequestContext(tenantId: $tenantId, userId: $userId));

        return $context;
    }
}
