<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Platform\Crypto\FieldEncryptor;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;

/**
 * Egyptian national IDs (Kotlin `NationalIds`): 14 digits, century digit 2/3 and an embedded
 * valid birth date. Stored encrypted plus a keyed hash (HMAC-SHA256 under the key derived for
 * `national-id`, hex), byte-compatible with the Kotlin columns.
 */
final readonly class NationalIds
{
    public function __construct(private FieldEncryptor $enc) {}

    public function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $s = (string) preg_replace('/\s/u', '', ImportChecks::latinDigits($raw));
        if ($s === '') {
            return null;
        }
        if (preg_match('/^[0-9]{14}$/', $s) !== 1) {
            throw new DomainProblem('invalid-national-id', 'National ID must be 14 digits');
        }
        $century = match ($s[0]) {
            '2' => 1900,
            '3' => 2000,
            default => throw new DomainProblem('invalid-national-id', 'National ID has an invalid century digit'),
        };
        if (! checkdate((int) substr($s, 3, 2), (int) substr($s, 5, 2), $century + (int) substr($s, 1, 2))) {
            throw new DomainProblem('invalid-national-id', 'National ID has an invalid birth date');
        }

        return $s;
    }

    public function hash(string $nid): string
    {
        return $this->enc->keyedHash('national-id', $nid);
    }

    public function encrypt(string $nid): string
    {
        return (string) $this->enc->encrypt($nid);
    }

    public function mask(?string $last4): ?string
    {
        return $last4 === null ? null : '**********'.$last4;
    }
}
