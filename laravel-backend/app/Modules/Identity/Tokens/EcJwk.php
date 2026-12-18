<?php

declare(strict_types=1);

namespace App\Modules\Identity\Tokens;

use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * An EC P-256 key in JWK form (RFC 7517/7518), the format of `TAALLAM_JWT_JWK` that the Kotlin
 * backend reads with Nimbus `ECKey.parse`. The same JSON works here, so tokens signed by either
 * side verify on the other (same `kid`).
 *
 * The private part is optional: a public-only key can verify (a previous key during rotation).
 */
final readonly class EcJwk
{
    /** DER of the OID prime256v1 (1.2.840.10045.3.1.7). */
    private const string P256_OID = "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";

    /** DER of the OID id-ecPublicKey (1.2.840.10045.2.1). */
    private const string EC_PUBLIC_KEY_OID = "\x06\x07\x2a\x86\x48\xce\x3d\x02\x01";

    /**
     * @param  string  $x  32 raw bytes
     * @param  string  $y  32 raw bytes
     * @param  string|null  $d  32 raw bytes, or null for a public key
     * @param  array<string, string>  $extra  other public members kept as given (`use`, `alg`)
     */
    private function __construct(
        public string $kid,
        private string $x,
        private string $y,
        private ?string $d,
        private array $extra = [],
    ) {}

    public static function fromJson(string $json): self
    {
        try {
            $jwk = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The JWK is not valid JSON', previous: $e);
        }

        return is_array($jwk) ? self::fromArray($jwk) : throw new InvalidArgumentException('The JWK must be a JSON object');
    }

    /** @param array<mixed> $jwk */
    public static function fromArray(array $jwk): self
    {
        if (($jwk['kty'] ?? null) !== 'EC' || ($jwk['crv'] ?? null) !== 'P-256') {
            throw new InvalidArgumentException('The JWK must be an EC key on the P-256 curve');
        }
        $coordinate = static function (string $name) use ($jwk): string {
            $value = $jwk[$name] ?? null;
            $bytes = is_string($value) ? Base64Url::decode($value) : '';

            return strlen($bytes) === 32 ? $bytes : throw new InvalidArgumentException("The JWK member {$name} must be 32 bytes");
        };
        $kid = $jwk['kid'] ?? null;
        if (! is_string($kid) || $kid === '') {
            throw new InvalidArgumentException('The JWK needs a kid');
        }
        $extra = array_filter(
            ['use' => $jwk['use'] ?? null, 'alg' => $jwk['alg'] ?? null],
            is_string(...),
        );

        return new self($kid, $coordinate('x'), $coordinate('y'), array_key_exists('d', $jwk) ? $coordinate('d') : null, $extra);
    }

    /** A new random key, as `ECKeyGenerator(Curve.P_256).keyID(kid)`. */
    public static function generate(?string $kid = null): self
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
            ?: throw new RuntimeException('Could not generate an EC key: '.openssl_error_string());
        $details = openssl_pkey_get_details($key);
        /** @var array{x: string, y: string, d: string} $ec */
        $ec = is_array($details) && is_array($details['ec'] ?? null) ? $details['ec'] : throw new RuntimeException('Could not read the EC key');
        $pad = static fn (string $bytes): string => str_pad($bytes, 32, "\0", STR_PAD_LEFT);

        return new self($kid ?? (string) Str::uuid(), $pad($ec['x']), $pad($ec['y']), $pad($ec['d']));
    }

    public function hasPrivateKey(): bool
    {
        return $this->d !== null;
    }

    /** @return array<string, string> the public JWK, as published in `/.well-known/jwks.json` */
    public function publicJwk(): array
    {
        return [
            'kty' => 'EC',
            ...$this->extra,
            'crv' => 'P-256',
            'kid' => $this->kid,
            'x' => Base64Url::encode($this->x),
            'y' => Base64Url::encode($this->y),
        ];
    }

    /** The private JWK as JSON, the value for `TAALLAM_JWT_JWK`. */
    public function toJson(): string
    {
        $d = $this->d ?? throw new RuntimeException('This JWK has no private part');

        return json_encode([...$this->publicJwk(), 'd' => Base64Url::encode($d)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * SEC1 `EC PRIVATE KEY` PEM (RFC 5915) for OpenSSL.
     *
     * @return non-empty-string
     */
    public function privatePem(): string
    {
        $d = $this->d ?? throw new RuntimeException('This JWK has no private part');
        $der = "\x30\x77\x02\x01\x01\x04\x20".$d
            ."\xa0\x0a".self::P256_OID
            ."\xa1\x44\x03\x42\x00\x04".$this->x.$this->y;

        return self::pem('EC PRIVATE KEY', $der);
    }

    /**
     * SubjectPublicKeyInfo PEM (RFC 5480) for OpenSSL.
     *
     * @return non-empty-string
     */
    public function publicPem(): string
    {
        $der = "\x30\x59\x30\x13".self::EC_PUBLIC_KEY_OID.self::P256_OID
            ."\x03\x42\x00\x04".$this->x.$this->y;

        return self::pem('PUBLIC KEY', $der);
    }

    /** @return non-empty-string */
    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN {$label}-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END {$label}-----\n";
    }
}
