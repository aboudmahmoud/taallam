<?php

declare(strict_types=1);

namespace App\Platform;

use InvalidArgumentException;

/**
 * How much the sign-in is guarded (`taallam.mode`, ADR-0024; Kotlin `RunMode`). Tenant
 * isolation, permissions and encryption are the same in every mode; a server that says
 * nothing runs as production.
 */
enum RunMode: string
{
    /** One tap signs in to an account of the demonstration institutions, with nothing to type. */
    case Stage = 'stage';

    /** The sign-in of production without its guards: the code is shown, no limits, locks or 2FA. */
    case Beta = 'beta';

    /** Every guard is on, and the server does not start without its keys. */
    case Production = 'production';

    public function guarded(): bool
    {
        return $this === self::Production;
    }

    public static function of(string $value): self
    {
        return self::tryFrom(strtolower(trim($value)))
            ?? throw new InvalidArgumentException("taallam.mode is '{$value}'; it must be stage, beta or production");
    }

    public static function current(): self
    {
        $mode = config('taallam.mode', 'production');

        return self::of(is_string($mode) ? $mode : 'production');
    }
}
