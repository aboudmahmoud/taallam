<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Identity\Tokens\EcJwk;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Callers\AllowedCaller;
use Tests\Support\OpenApiContract;
use Tests\Support\SchemaFingerprint;

abstract class TestCase extends BaseTestCase
{
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        // Tables of the test fixtures, migrated with the application's own by RefreshDatabase.
        $this->app->make('migrator')->path(__DIR__.'/Fixtures/migrations');

        // The tests themselves may set contexts; Tests\Fixtures\Callers\Rogue stays outside.
        config(['tenancy.system_callers' => [
            ...config('tenancy.system_callers'),
            self::class,
            'Tests\\Support\\',
            AllowedCaller::class,
            'P\\Tests\\',
        ]]);
        config(['tenancy.checked_job_namespaces' => ['App\\', 'Tests\\Fixtures\\']]);

        // Without a local .env.testing (CI), one signing key per test process, as the Kotlin tests.
        if (trim((string) config('taallam.security.jwt.jwk')) === '') {
            config(['taallam.security.jwt.jwk' => self::$testJwk ??= EcJwk::generate('integration-tests')->toJson()]);
        }
    }

    private static ?string $testJwk = null;

    /** For tests that manage their own data instead of RefreshDatabase. */
    public function migrateOnce(): void
    {
        if (! RefreshDatabaseState::$migrated) {
            SchemaFingerprint::migrateIfChanged(fn () => $this->artisan('migrate:fresh'));
            RefreshDatabaseState::$migrated = true;
        }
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
    public function actingInTenant(?string $tenantId, ?string $userId = null): TenantContext
    {
        return $this->setContext(new RequestContext(tenantId: $tenantId, userId: $userId));
    }

    public function setContext(?RequestContext $context): TenantContext
    {
        $tenantContext = $this->app->make(TenantContext::class);
        $tenantContext->set($context);

        return $tenantContext;
    }
}
