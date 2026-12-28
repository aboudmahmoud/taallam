<?php

declare(strict_types=1);

namespace App\Modules\People\Support;

use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Imports\ImportChecks;

/** Phone normalization shared by guardians and staff (Kotlin `Phones`). */
final class Phones
{
    public static function require(?string $raw, string $field): string
    {
        return ImportChecks::normalizePhone($raw) ?? throw new DomainProblem('invalid-phone', "{$field} must be a valid mobile number");
    }

    public static function optional(?string $raw, string $field): ?string
    {
        return $raw === null || trim($raw) === '' ? null : self::require($raw, $field);
    }
}
