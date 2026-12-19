<?php

declare(strict_types=1);

/* P13-T04: the response headers, CORS rules and per-address code limit of the Kotlin API's security setup. */

use App\Platform\RunMode;
use Tests\Support\Identity\Provisioning;
use Tests\Support\RefreshDatabase;

uses(RefreshDatabase::class);

it('sends the Spring Security headers on every answer, errors included', function (string $uri): void {
    $r = $this->getJson($uri);
    expect($r->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; frame-ancestors 'none'")
        ->and($r->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($r->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($r->headers->get('Cache-Control'))->toContain('no-store')
        ->and($r->headers->has('Strict-Transport-Security'))->toBeFalse();
    expect($this->getJson('https://localhost'.$uri)->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000 ; includeSubDomains');
})->with(['/api/v1/auth/me', '/api/v1/nothing-here', '/.well-known/jwks.json']);

it('allows only the configured web origins', function (): void {
    $preflight = fn (string $origin) => $this->call('OPTIONS', '/api/v1/auth/me', [], [], [], [
        'HTTP_ORIGIN' => $origin, 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization',
    ]);
    $ok = $preflight('http://localhost:5173');
    expect($ok->headers->get('Access-Control-Allow-Origin'))->toBe('http://localhost:5173')
        ->and(strtolower((string) $ok->headers->get('Access-Control-Allow-Headers')))->toContain('authorization');
    // Another origin is never echoed back (with one configured origin, the CORS layer names that one), so browsers refuse.
    expect($preflight('https://evil.example')->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example');
    expect($this->getJson('/api/v1/auth/me', ['Origin' => 'http://localhost:5173'])->headers->get('Access-Control-Expose-Headers'))->toContain('X-Request-Id');
});

it('limits how many codes one address may ask for, with Retry-After', function (): void {
    Provisioning::provision('rl-school', '+201000001501');
    config(['taallam.security.otp_requests_per_minute' => 3]);
    $ask = fn () => $this->postJson('/api/v1/auth/phone/request', ['phone' => '+201000001599']);
    foreach (range(1, 3) as $i) {
        expect($ask()->status())->not->toBe(429);
    }
    $limited = $ask()->assertStatus(429)->assertJsonPath('code', 'rate-limited');
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0);
    $this->postJson('/api/v1/auth/otp/request', ['phone' => '+201000001599', 'tenantCode' => 'rl-school'])->assertStatus(429);
    // Beta has no code limits, as in Kotlin.
    expect(RunMode::current())->not->toBe(RunMode::Beta);
});

it('has no per-address code limit unless one is configured, as Kotlin', function (): void {
    Provisioning::provision('rl-off', '+201000001502');
    expect(config('taallam.security.otp_requests_per_minute'))->toBe(0);
    foreach (range(1, 25) as $i) {
        expect($this->postJson('/api/v1/auth/phone/request', ['phone' => '+20100000'.(1600 + $i)])->status())->not->toBe(429);
    }
});
