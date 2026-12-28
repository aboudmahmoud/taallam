<?php

declare(strict_types=1);

namespace App\Modules\Identity\Tokens;

use App\Platform\RunMode;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Ecdsa\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use RuntimeException;
use Throwable;

/**
 * Issues and verifies the ES256 access tokens (ADR-0004, ADR-0013; Kotlin `TokenService`).
 *
 * The signing key is the JWK of `taallam.security.jwt.jwk` (`TAALLAM_JWT_JWK`), the same JSON the
 * Kotlin backend reads, so tokens of either side verify on the other. Without it an ephemeral key
 * is generated, which only stage and beta allow: in production every restart would sign everyone
 * out. Keys of `taallam.security.jwt.previous_jwks` (a JWK or a JWK Set) still verify tokens
 * during a key rotation and are published with the current one.
 *
 * Verification follows Spring's resource server: ES256 signature by the key the `kid` names (any
 * key when the token has no `kid`), issuer, and `exp`/`nbf` with 60 seconds of clock skew. The
 * audience is not checked, as in Kotlin.
 */
final class TokenService
{
    public const string AUDIENCE = 'taallam-api';

    private const int CLOCK_SKEW_SECONDS = 60;

    /** @var array<string, EcJwk> kid => verification key, current first */
    private array $verificationKeys = [];

    /** @var non-empty-string */
    private readonly string $issuer;

    /**
     * @param  list<EcJwk>  $previous
     */
    public function __construct(
        private readonly EcJwk $key,
        string $issuer,
        private readonly int $accessTtlSeconds,
        array $previous = [],
    ) {
        $this->issuer = $issuer !== '' ? $issuer : throw new RuntimeException('The token issuer must not be empty');
        if (! $key->hasPrivateKey()) {
            throw new RuntimeException('The signing JWK (TAALLAM_JWT_JWK) must contain the private part d');
        }
        $this->verificationKeys[$key->kid] = $key;
        foreach ($previous as $old) {
            $this->verificationKeys[$old->kid] ??= $old;
        }
    }

    /** From configuration; in production (guarded mode) the key is required. */
    public static function fromConfig(RunMode $mode): self
    {
        $jwk = config('taallam.security.jwt.jwk');
        $issuer = config('taallam.security.jwt.issuer');
        $ttl = new DateInterval((string) config('taallam.security.jwt.access_ttl', 'PT10M'));
        $seconds = (new DateTimeImmutable('@0'))->add($ttl)->getTimestamp();

        if (is_string($jwk) && trim($jwk) !== '') {
            $key = EcJwk::fromJson(trim($jwk));
        } elseif ($mode->guarded()) {
            throw new RuntimeException('Set TAALLAM_JWT_JWK to an EC P-256 private key (JWK): without it, everyone is signed out at each restart');
        } else {
            Log::warning('No taallam.security.jwt.jwk configured: generating an ephemeral signing key (development only)');
            $key = EcJwk::generate();
        }

        return new self($key, is_string($issuer) ? $issuer : 'https://taallam.app', $seconds, self::previousKeys());
    }

    /** @return array{keys: list<array<string, string>>} the public keys for `/.well-known/jwks.json` */
    public function publicJwks(): array
    {
        return ['keys' => array_values(array_map(static fn (EcJwk $k): array => $k->publicJwk(), $this->verificationKeys))];
    }

    /**
     * @param  list<string>  $amr
     */
    public function issueAccessToken(string $userId, string $tenantId, ?string $assignmentId, string $sessionId, array $amr, ?DateTimeImmutable $now = null): IssuedToken
    {
        $now = self::seconds($now);
        $claims = ['tid' => $tenantId, 'sid' => $sessionId, 'amr' => $amr];
        if ($assignmentId !== null) {
            $claims['ctx'] = $assignmentId;
        }

        return new IssuedToken($this->sign($userId, $now, $now->modify("+{$this->accessTtlSeconds} seconds"), $claims), $this->accessTtlSeconds);
    }

    /** A token for an operator inside a consenting tenant: bound to the support session, never outliving it, and not renewable. */
    public function issueSupportToken(string $operatorUserId, string $tenantId, string $supportSessionId, DateTimeImmutable $until, ?DateTimeImmutable $now = null): IssuedToken
    {
        $now = self::seconds($now);
        $expires = min($now->modify("+{$this->accessTtlSeconds} seconds"), self::seconds($until));
        $token = $this->sign($operatorUserId, $now, $expires, ['tid' => $tenantId, 'ssid' => $supportSessionId, 'amr' => ['support']]);

        return new IssuedToken($token, $expires->getTimestamp() - $now->getTimestamp());
    }

    /** The claims of a valid token, or null for anything that does not verify. */
    public function verify(string $jwt): ?AccessClaims
    {
        if ($jwt === '') {
            return null;
        }

        try {
            $token = (new Parser(new JoseEncoder))->parse($jwt);
        } catch (Throwable) {
            return null;
        }
        if (! $token instanceof UnencryptedToken || $token->headers()->get('alg') !== 'ES256') {
            return null;
        }

        $kid = $token->headers()->get('kid');
        $candidates = is_string($kid) ? array_filter([$this->verificationKeys[$kid] ?? null]) : $this->verificationKeys;
        $validator = new Validator;
        $time = new ValidTimestamps(Date::now()->toDateTimeImmutable(), self::CLOCK_SKEW_SECONDS);

        foreach ($candidates as $candidate) {
            $signed = new SignedWith(new Sha256, InMemory::plainText($candidate->publicPem()));
            if ($validator->validate($token, $signed, new IssuedBy($this->issuer), $time)) {
                return self::claims($token);
            }
        }

        return null;
    }

    /**
     * @param  array<non-empty-string, mixed>  $claims
     */
    private function sign(string $subject, DateTimeImmutable $now, DateTimeImmutable $expires, array $claims): string
    {
        $builder = (new Builder(new JoseEncoder, ChainedFormatter::default()))
            ->withHeader('kid', $this->key->kid)
            ->issuedBy($this->issuer)
            ->relatedTo($subject !== '' ? $subject : throw new RuntimeException('A token needs a subject'))
            ->permittedFor(self::AUDIENCE)
            ->issuedAt($now)
            ->expiresAt($expires)
            ->identifiedBy((string) Str::uuid());
        foreach ($claims as $name => $value) {
            $builder = $builder->withClaim($name, $value);
        }

        return $builder->getToken(new Sha256, InMemory::plainText($this->key->privatePem()))->toString();
    }

    private static function claims(UnencryptedToken $token): ?AccessClaims
    {
        $claims = $token->claims();
        $sub = $claims->get('sub');
        if (! is_string($sub) || ! Str::isUuid($sub)) {
            return null;
        }
        $amr = $claims->get('amr');

        return new AccessClaims(
            strtolower($sub),
            self::uuidClaim($claims, 'tid'),
            self::uuidClaim($claims, 'ctx'),
            self::uuidClaim($claims, 'sid'),
            self::uuidClaim($claims, 'ssid'),
            is_array($amr) ? array_values(array_filter($amr, is_string(...))) : [],
        );
    }

    /** @param non-empty-string $name */
    private static function uuidClaim(DataSet $claims, string $name): ?string
    {
        $value = $claims->get($name);

        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    /** JWT times are whole seconds (Nimbus writes integers; lcobucci would write fractions). */
    private static function seconds(?DateTimeImmutable $at): DateTimeImmutable
    {
        $timestamp = ($at ?? Date::now()->toDateTimeImmutable())->getTimestamp();

        return (new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('UTC'));
    }

    /** @return list<EcJwk> */
    private static function previousKeys(): array
    {
        $json = config('taallam.security.jwt.previous_jwks');
        if (! is_string($json) || trim($json) === '') {
            return [];
        }
        $decoded = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return [];
        }
        $keys = isset($decoded['keys']) && is_array($decoded['keys']) ? $decoded['keys'] : [$decoded];

        return array_values(array_map(static fn (mixed $k): EcJwk => EcJwk::fromArray(is_array($k) ? $k : []), $keys));
    }
}
