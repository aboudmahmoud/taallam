<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\DomainProblem;

/** Signed check-in payload shown as a QR code (Kotlin `CheckInSigner`): `TQ1.<claims>.<hmac>`; it names the tenant and the booking only. */
final readonly class CheckInSigner
{
    private string $key;

    public function __construct(FieldEncryptor $enc)
    {
        $this->key = $enc->derivedKey('tutoring-check-in');
    }

    public function sign(string $tenantId, string $bookingId): string
    {
        $body = self::b64(json_encode(['t' => $tenantId, 'b' => $bookingId], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return 'TQ1.'.$body.'.'.self::b64($this->mac($body));
    }

    /** @return array{t: string, b: string} */
    public function verify(string $payload): array
    {
        $parts = explode('.', trim($payload));
        if (count($parts) !== 3 || $parts[0] !== 'TQ1') {
            throw new DomainProblem('invalid-qr', "Not a Ta'allam booking code");
        }
        $sig = base64_decode(strtr($parts[2], '-_', '+/'), true);
        if ($sig === false || ! hash_equals($this->mac($parts[1]), $sig)) {
            throw new DomainProblem('invalid-qr', 'The booking code is not valid');
        }
        $c = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        if (! is_array($c) || ! is_string($c['t'] ?? null) || ! is_string($c['b'] ?? null)) {
            throw new DomainProblem('invalid-qr', 'The booking code is not valid');
        }

        return ['t' => $c['t'], 'b' => $c['b']];
    }

    private function mac(string $data): string
    {
        return hash_hmac('sha256', $data, $this->key, true);
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
