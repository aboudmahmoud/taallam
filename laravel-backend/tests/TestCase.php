<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Identity\Tokens\EcJwk;
use App\Modules\Tenancy\TenancyApi;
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

    /**
     * Each HTTP call of a test is a new request, as under PHP-FPM: controllers (and the run mode
     * they were built with) and the memoised tenant data start afresh. Other scoped instances
     * stay, since tests replace some of them (the authenticator) for all their requests.
     *
     * @param  array<mixed>  $parameters
     * @param  array<mixed>  $cookies
     * @param  array<mixed>  $files
     * @param  array<mixed>  $server
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetInstance(TenancyApi::class);
        foreach ($this->app->make('router')->getRoutes() as $route) {
            $route->flushController();
        }

        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        self::auditContract((string) $method, (string) $uri, $response->baseResponse);

        return $response;
    }

    /**
     * Contract audit (P13-T03): with TAALLAM_CONTRACT_AUDIT set to a file, every API response of the whole suite is checked
     * against the OpenAPI contract and each mismatch is written there as a JSON line, without failing the test.
     */
    private static function auditContract(string $method, string $uri, Response $response): void
    {
        $file = getenv('TAALLAM_CONTRACT_AUDIT');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        if (! is_string($file) || $file === '' || ! str_starts_with($path, '/api/v1/') || str_starts_with($path, '/api/v1/_') || str_ends_with($path, '/content')) {
            return;
        }
        try {
            $operation = OpenApiContract::operationFor($method, $uri);
            OpenApiContract::assertResponseMatches($method, $uri, $response);
        } catch (\Throwable $e) {
            $line = ['op' => isset($operation) ? strtoupper($method).' '.$operation->path() : strtoupper($method).' '.$path, 'status' => $response->getStatusCode(),
                'why' => mb_substr(explode("\nBody:", $e->getMessage())[0], 0, 600), 'body' => mb_substr((string) $response->getContent(), 0, 300)];
            file_put_contents($file, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
        }
    }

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
