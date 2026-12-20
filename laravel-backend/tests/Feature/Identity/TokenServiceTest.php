<?php

declare(strict_types=1);

use App\Modules\Identity\Tokens\Base64Url;
use App\Modules\Identity\Tokens\EcJwk;
use App\Modules\Identity\Tokens\TokenService;
use App\Platform\RunMode;
use Illuminate\Support\Facades\Date;

/*
| ES256 access tokens (P03-T01; Kotlin TokenService, ADR-0004/0013). The fixture tokens were
| signed outside PHP (tests/Fixtures/identity/foreign-tokens.json) in the layout of Nimbus,
| so a token of the Kotlin backend with the same key verifies here.
*/

/** @return array{jwk: array<string, string>, valid: string, expired: string, otherIssuer: string, claims: array<string, mixed>} */
function foreignTokens(): array
{
    /** @var array{jwk: array<string, string>, valid: string, expired: string, otherIssuer: string, claims: array<string, mixed>} */
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/identity/foreign-tokens.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array{0: array<string, mixed>, 1: array<string, mixed>} header and claims, unverified */
function jwtParts(string $jwt): array
{
    [$header, $claims] = explode('.', $jwt);

    return [
        json_decode(Base64Url::decode($header), true, flags: JSON_THROW_ON_ERROR),
        json_decode(Base64Url::decode($claims), true, flags: JSON_THROW_ON_ERROR),
    ];
}

it('issues an ES256 token with the claims of the Kotlin token', function (): void {
    $key = EcJwk::generate('k1');
    $tokens = new TokenService($key, 'https://taallam.app', 600);
    $issued = $tokens->issueAccessToken('0190a4c2-0000-7000-8000-0000000000a1', '0190a4c2-0000-7000-8000-0000000000b1', null, '0190a4c2-0000-7000-8000-0000000000c1', ['pwd', 'otp']);
    [$header, $claims] = jwtParts($issued->value);

    expect($issued->expiresInSeconds)->toBe(600)
        ->and($header)->toMatchArray(['alg' => 'ES256', 'kid' => 'k1'])
        ->and($claims)->toMatchArray([
            'iss' => 'https://taallam.app',
            'sub' => '0190a4c2-0000-7000-8000-0000000000a1',
            'aud' => 'taallam-api',
            'tid' => '0190a4c2-0000-7000-8000-0000000000b1',
            'sid' => '0190a4c2-0000-7000-8000-0000000000c1',
            'amr' => ['pwd', 'otp'],
        ])
        ->and($claims)->not->toHaveKey('ctx')
        ->and($claims['exp'] - $claims['iat'])->toBe(600)
        ->and($claims['iat'])->toBeInt()
        ->and($claims['jti'])->toBeString();

    $verified = $tokens->verify($issued->value);
    expect($verified?->userId)->toBe('0190a4c2-0000-7000-8000-0000000000a1')
        ->and($verified?->assignmentId)->toBeNull()
        ->and($verified?->amr)->toBe(['pwd', 'otp']);
});

it('verifies a token signed elsewhere with the same key, and only a valid one', function (): void {
    $fixture = foreignTokens();
    $tokens = new TokenService(EcJwk::fromArray($fixture['jwk']), 'https://taallam.app', 600);

    $claims = $tokens->verify($fixture['valid']);
    expect($claims?->userId)->toBe($fixture['claims']['sub'])
        ->and($claims?->tenantId)->toBe($fixture['claims']['tid'])
        ->and($claims?->sessionId)->toBe($fixture['claims']['sid'])
        ->and($claims?->assignmentId)->toBe($fixture['claims']['ctx'])
        ->and($claims?->amr)->toBe(['otp'])
        ->and($tokens->verify($fixture['expired']))->toBeNull()
        ->and($tokens->verify($fixture['otherIssuer']))->toBeNull()
        ->and($tokens->verify(substr($fixture['valid'], 0, -4).'AAAA'))->toBeNull()
        ->and($tokens->verify('not-a-jwt'))->toBeNull();

    // Another key with the same kid, or a token without a known kid, does not verify.
    expect((new TokenService(EcJwk::generate('kotlin-fixture'), 'https://taallam.app', 600))->verify($fixture['valid']))->toBeNull()
        ->and((new TokenService(EcJwk::generate('other'), 'https://taallam.app', 600))->verify($fixture['valid']))->toBeNull();
});

it('allows a minute of clock skew on the expiry, as Spring', function (): void {
    $tokens = new TokenService(EcJwk::generate('k1'), 'https://taallam.app', 600);
    $token = $tokens->issueAccessToken('0190a4c2-0000-7000-8000-0000000000a1', '0190a4c2-0000-7000-8000-0000000000b1', null, '0190a4c2-0000-7000-8000-0000000000c1', ['otp'])->value;

    Date::setTestNow(now()->addSeconds(600 + 50));
    expect($tokens->verify($token))->not->toBeNull();
    Date::setTestNow(now()->addSeconds(20));
    expect($tokens->verify($token))->toBeNull();
    Date::setTestNow();
});

it('keeps accepting the previous key during a rotation and publishes only public keys', function (): void {
    $old = EcJwk::generate('old');
    $oldToken = (new TokenService($old, 'https://taallam.app', 600))
        ->issueAccessToken('0190a4c2-0000-7000-8000-0000000000a1', '0190a4c2-0000-7000-8000-0000000000b1', null, '0190a4c2-0000-7000-8000-0000000000c1', ['otp'])->value;
    $public = EcJwk::fromArray($old->publicJwk());
    $tokens = new TokenService(EcJwk::generate('new'), 'https://taallam.app', 600, [$public]);

    expect($tokens->verify($oldToken))->not->toBeNull()
        ->and(array_column($tokens->publicJwks()['keys'], 'kid'))->toBe(['new', 'old'])
        ->and(json_encode($tokens->publicJwks()))->not->toContain('"d"');
});

it('reads and writes the JWK of TAALLAM_JWT_JWK', function (): void {
    $key = EcJwk::generate('round-trip');
    $again = EcJwk::fromJson($key->toJson());

    expect($again->publicJwk())->toBe($key->publicJwk())
        ->and($again->hasPrivateKey())->toBeTrue()
        ->and(fn (): EcJwk => EcJwk::fromJson('{"kty":"RSA"}'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): TokenService => new TokenService(EcJwk::fromArray($key->publicJwk()), 'i', 600))->toThrow(RuntimeException::class, 'private part');
});

it('ends a support token with its support session', function (): void {
    $tokens = new TokenService(EcJwk::generate('k1'), 'https://taallam.app', 600);
    $now = new DateTimeImmutable('@1798761600');
    $issued = $tokens->issueSupportToken('0190a4c2-0000-7000-8000-0000000000a1', '0190a4c2-0000-7000-8000-0000000000b1', '0190a4c2-0000-7000-8000-0000000000e1', $now->modify('+120 seconds'), $now);
    [, $claims] = jwtParts($issued->value);

    expect($issued->expiresInSeconds)->toBe(120)
        ->and($claims)->toMatchArray(['ssid' => '0190a4c2-0000-7000-8000-0000000000e1', 'amr' => ['support'], 'exp' => 1798761720])
        ->and($claims)->not->toHaveKey('sid');
});

it('requires the signing key in production only (RunModeIT)', function (): void {
    config(['taallam.security.jwt.jwk' => '']);

    expect(fn (): TokenService => TokenService::fromConfig(RunMode::Production))->toThrow(RuntimeException::class, 'TAALLAM_JWT_JWK')
        ->and(TokenService::fromConfig(RunMode::Beta))->toBeInstanceOf(TokenService::class)
        ->and(TokenService::fromConfig(RunMode::Stage))->toBeInstanceOf(TokenService::class);
});
