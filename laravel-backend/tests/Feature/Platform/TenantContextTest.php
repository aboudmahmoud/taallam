<?php

declare(strict_types=1);

use App\Platform\Tenancy\Contracts\RequestAuthenticator;
use App\Platform\Tenancy\Contracts\TenantCodeResolver;
use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Support\Facades\Route;
use Tests\Support\Fakes\FakeTenantCodes;
use Tests\Support\Fakes\HeaderAuthenticator;

const TENANT_A = '0190a4c2-0000-7000-8000-00000000000a';
const TENANT_B = '0190a4c2-0000-7000-8000-00000000000b';

beforeEach(function (): void {
    app()->instance(TenantCodeResolver::class, new FakeTenantCodes(['alpha' => TENANT_A, 'beta' => TENANT_B]));
    app()->instance(RequestAuthenticator::class, new HeaderAuthenticator);

    Route::middleware('api')->get('/api/v1/_test/context', fn (TenantContext $context): array => [
        'tenant' => $context->tenantIdOrNull(),
        'user' => $context->userIdOrNull(),
        'requestId' => $context->current()?->requestId,
        'locale' => app()->getLocale(),
    ]);
    Route::middleware('api')->get('/api/v1/_test/tenant', fn (TenantContext $context): array => ['tenant' => $context->tenantId()]);
});

it('throws when the tenant is read without a context', function (): void {
    $context = new TenantContext;

    expect(fn (): string => $context->tenantId())->toThrow(TenantContextMissing::class)
        ->and(fn (): RequestContext => $context->require())->toThrow(TenantContextMissing::class)
        ->and($context->tenantIdOrNull())->toBeNull();
});

it('throws when a context without tenant is asked for its tenant', function (): void {
    $context = new TenantContext;
    $context->set(new RequestContext(tenantId: null, requestId: 'r1'));

    expect(fn (): string => $context->tenantId())->toThrow(TenantContextMissing::class);
});

it('restores the previous context after runWith, also on failure', function (): void {
    $context = new TenantContext;
    $context->set(new RequestContext(TENANT_A));

    expect($context->runWith(new RequestContext(TENANT_B), fn (): string => $context->tenantId()))->toBe(TENANT_B)
        ->and($context->tenantId())->toBe(TENANT_A);

    try {
        $context->runWith(new RequestContext(TENANT_B), fn (): never => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect($context->tenantId())->toBe(TENANT_A);
});

it('resolves the tenant of an anonymous request from X-Tenant-Code', function (): void {
    $this->getJson('/api/v1/_test/context', ['X-Tenant-Code' => 'alpha'])
        ->assertOk()
        ->assertJson(['tenant' => TENANT_A, 'user' => null]);
});

it('leaks nothing into the next request', function (): void {
    $this->getJson('/api/v1/_test/context', ['X-Test-User' => 'u-1', 'X-Test-Tenant' => TENANT_A])
        ->assertOk()->assertJson(['tenant' => TENANT_A, 'user' => 'u-1']);

    expect(resolve(TenantContext::class)->current())->toBeNull();

    $this->getJson('/api/v1/_test/context')
        ->assertOk()->assertJson(['tenant' => null, 'user' => null]);

    $this->getJson('/api/v1/_test/context', ['X-Tenant-Code' => 'beta'])
        ->assertOk()->assertJson(['tenant' => TENANT_B]);

    $this->getJson('/api/v1/_test/context', ['X-Tenant-Code' => 'unknown'])
        ->assertOk()->assertJson(['tenant' => null]);
});

it('fails closed when a handler needs a tenant that the request does not have', function (): void {
    $this->getJson('/api/v1/_test/tenant', ['X-Tenant-Code' => 'alpha'])->assertOk()->assertJson(['tenant' => TENANT_A]);
    $this->getJson('/api/v1/_test/tenant')->assertStatus(500);
    expect(resolve(TenantContext::class)->current())->toBeNull();
});

it('keeps or generates the request id and echoes it', function (): void {
    $this->getJson('/api/v1/_test/context', ['X-Request-Id' => 'req-123'])
        ->assertHeader('X-Request-Id', 'req-123')
        ->assertJson(['requestId' => 'req-123']);

    $generated = $this->getJson('/api/v1/_test/context')->headers->get('X-Request-Id');
    expect($generated)->toMatch('/^[0-9a-f-]{36}$/');

    $long = str_repeat('x', 100);
    expect($this->getJson('/api/v1/_test/context', ['X-Request-Id' => $long])->json('requestId'))->toBe(str_repeat('x', 64));
});

it('chooses the locale from Accept-Language, Arabic by default', function (): void {
    // (the test client sends `en-us` unless told otherwise)
    expect($this->getJson('/api/v1/_test/context', ['Accept-Language' => ''])->json('locale'))->toBe('ar')
        ->and($this->getJson('/api/v1/_test/context', ['Accept-Language' => 'ar-EG'])->json('locale'))->toBe('ar')
        ->and($this->getJson('/api/v1/_test/context', ['Accept-Language' => 'en-US,en'])->json('locale'))->toBe('en');
});

it('sets a request id on responses of unknown routes too', function (): void {
    $this->getJson('/api/v1/nowhere', ['X-Request-Id' => 'req-404'])->assertNotFound()->assertHeader('X-Request-Id', 'req-404');
});
