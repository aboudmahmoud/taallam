<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Platform\Http\Problems\DomainProblem;
use SensitiveParameter;

/** Kotlin `PasswordPolicy`: at least 10 characters and not one of the most common ones. */
final class PasswordPolicy
{
    private const array COMMON = ['1234567890', 'password123', 'qwertyuiop', '0123456789'];

    public static function validate(#[SensitiveParameter] string $password): void
    {
        // Kotlin's String.length counts UTF-16 units.
        if (strlen(mb_convert_encoding($password, 'UTF-16', 'UTF-8')) < 20) {
            throw new DomainProblem('weak-password', 'Password must be at least 10 characters');
        }
        if (in_array(mb_strtolower($password), self::COMMON, true)) {
            throw new DomainProblem('weak-password', 'Password is too common');
        }
    }
}
