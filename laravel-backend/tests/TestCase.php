<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OpenApiContract;

abstract class TestCase extends BaseTestCase
{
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
}
