<?php

declare(strict_types=1);

namespace App\Modules\People\IdCards;

use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\DomainProblem;
use JsonException;

/**
 * QR payload of an ID card (R2.4, Kotlin `IdCardSigner`): `TA1.<base64url(json)>.<base64url(HMAC-SHA256)>` under the
 * key derived as "id-card", so cards signed by either backend verify on the other. The card never carries a raw
 * database id alone; the API verifies the signature and tenant before resolving the holder.
 */
final readonly class IdCardSigner
{
    public function __construct(private FieldEncryptor $enc) {}

    public function sign(string $tenantId, string $studentId, string $code, int $issuedAtEpochSecond): string
    {
        $body = self::b64(json_encode(['t' => $tenantId, 's' => $studentId, 'c' => $code, 'iat' => $issuedAtEpochSecond], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 'TA1.'.$body.'.'.self::b64($this->mac($body));
    }

    /** @return array{t: string, s: string, c: string, iat: int} */
    public function verify(string $payload): array
    {
        $parts = explode('.', trim($payload));
        if (count($parts) !== 3 || $parts[0] !== 'TA1') {
            throw new DomainProblem('invalid-card', "Not a Ta'allam ID card");
        }
        $sig = self::unb64($parts[2]);
        if ($sig === null || ! hash_equals($this->mac($parts[1]), $sig)) {
            throw new DomainProblem('invalid-card', 'The card signature is not valid');
        }
        try {
            $claims = json_decode((string) self::unb64($parts[1]), true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $claims = null;
        }
        if (! is_array($claims) || ! is_string($claims['t'] ?? null) || ! is_string($claims['s'] ?? null) || ! is_string($claims['c'] ?? null) || ! is_int($claims['iat'] ?? null)) {
            throw new DomainProblem('invalid-card', "Not a Ta'allam ID card");
        }

        return ['t' => strtolower($claims['t']), 's' => strtolower($claims['s']), 'c' => $claims['c'], 'iat' => $claims['iat']];
    }

    private function mac(string $data): string
    {
        return hash_hmac('sha256', $data, $this->enc->derivedKey('id-card'), true);
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** Java's URL decoder: the URL alphabet, padding optional. */
    private static function unb64(string $text): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]*={0,2}$/', $text) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($text, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
