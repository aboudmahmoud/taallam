<?php

declare(strict_types=1);

namespace App\Demo;

use App\Platform\Outbox\OutboxRelay;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The server's own public API, called inside this process: every rule, permission and event of a real request applies to
 * the demonstration data too. The clock is moved to the day being lived, so a mark of October is entered in October.
 */
final class DemoApi
{
    /** A session ends after weeks; well before that a new one is started. */
    private const int SESSION_DAYS = 14;

    /** @var array<string, array{0: string, 1: CarbonImmutable}> "tenant user" => access token, since when */
    private array $tokens = [];

    public int $calls = 0;

    public function __construct(private readonly Application $app, private readonly Router $router, private readonly OutboxRelay $relay) {}

    /** Moves the clock; sessions of a later day are not valid on an earlier one, so going back starts new sessions. */
    public function at(CarbonImmutable $instant): void
    {
        if ($instant < CarbonImmutable::now()) {
            $this->tokens = [];
        }
        CarbonImmutable::setTestNow($instant);
    }

    /** A session of the user by the stage mode's one tap, as the sign-in screen does it. */
    public function token(string $tenant, string $userId): string
    {
        $now = CarbonImmutable::now();
        $held = $this->tokens["{$tenant} {$userId}"] ?? null;
        if ($held === null || $held[1]->addDays(self::SESSION_DAYS) < $now) {
            $held = [$this->call('POST', '/auth/token', null, ['grantType' => 'quick', 'tenantCode' => $tenant, 'userId' => $userId, 'deviceName' => 'Demo data'])->text('accessToken'), $now];
            $this->tokens["{$tenant} {$userId}"] = $held;
        }

        return $held[0];
    }

    /**
     * @param  array<array-key, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    public function call(string $method, string $path, ?string $token, ?array $body = null, array $headers = []): DemoJson
    {
        $this->calls++;
        // Each call is a request of its own, as under PHP-FPM.
        $this->app->forgetScopedInstances();
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if ($route->controller !== null) {
                $route->flushController();
            }
        }
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];
        foreach ($headers + ($token === null ? [] : ['Authorization' => "Bearer {$token}"]) as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $content = $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        $request = Request::create("/api/v1{$path}", $method, [], [], [], $server, $content);
        $response = $this->app->make(Kernel::class)->handle($request);
        $status = $response->getStatusCode();
        $text = (string) $response->getContent();
        $this->app->make(TenantContext::class)->set(null);
        if ($status < 200 || $status > 299) {
            throw new RuntimeException("{$method} {$path} answered {$status}: ".mb_substr($text, 0, 500));
        }

        return new DemoJson($text === '' ? [] : json_decode($text, true));
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public function post(string $token, string $path, array $body = [], array $headers = []): DemoJson
    {
        return $this->call('POST', $path, $token, $body, $headers + ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public function get(string $token, string $path): DemoJson
    {
        return $this->call('GET', $path, $token);
    }

    /** Delivers the events written so far to everyone who listens. */
    public function deliver(): void
    {
        while ($this->relay->relayOnce() > 0) {
            // until the outbox is empty
        }
    }

    /** The result of a background job; jobs run at once while the data is made. */
    public function job(string $token, DemoJson $job): DemoJson
    {
        $done = $this->get($token, '/jobs/'.$job->id());
        if ($done->text('status') !== 'SUCCEEDED') {
            throw new RuntimeException('The job did not succeed: '.json_encode($done->raw(), JSON_UNESCAPED_UNICODE));
        }

        return $done;
    }
}
