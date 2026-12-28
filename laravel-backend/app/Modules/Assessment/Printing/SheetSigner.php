<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Printing;

use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\DomainProblem;

/**
 * QR on a bubble sheet (R13.2, Kotlin `SheetSigner`): `TB1.<base64url(json)>.<base64url(HMAC-SHA256)>` with the tenant,
 * exam, variant and student, so a scanned sheet is graded against the right key and cannot be forged for another exam.
 */
final readonly class SheetSigner
{
    private string $key;

    public function __construct(FieldEncryptor $enc)
    {
        $this->key = $enc->derivedKey('bubble-sheet');
    }

    public function sign(string $tenantId, string $examId, string $variant, ?string $studentId): string
    {
        $body = self::b64(json_encode(['t' => $tenantId, 'e' => $examId, 'v' => $variant, 's' => $studentId], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return 'TB1.'.$body.'.'.self::b64($this->mac($body));
    }

    /** @return array{t: string, e: string, v: string, s: string|null} */
    public function verify(string $payload): array
    {
        $parts = explode('.', trim($payload));
        if (count($parts) !== 3 || $parts[0] !== 'TB1') {
            throw new DomainProblem('invalid-sheet', "Not a Ta'allam answer sheet");
        }
        $sig = base64_decode(strtr($parts[2], '-_', '+/'), true);
        if ($sig === false || ! hash_equals($this->mac($parts[1]), $sig)) {
            throw new DomainProblem('invalid-sheet', 'The sheet signature is not valid');
        }
        $c = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        if (! is_array($c) || ! is_string($c['t'] ?? null) || ! is_string($c['e'] ?? null) || ! is_string($c['v'] ?? null)) {
            throw new DomainProblem('invalid-sheet', 'The sheet signature is not valid');
        }

        return ['t' => $c['t'], 'e' => $c['e'], 'v' => $c['v'], 's' => is_string($c['s'] ?? null) ? $c['s'] : null];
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
