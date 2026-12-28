<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\SystemAccessDenied;

/**
 * Only allow-listed code may set the tenant context or act as system/platform (03 §5.1 L6):
 * the platform kernel itself, and the module classes named in config `tenancy.system_callers`
 * (back office, phone sign-in, sweeps, support sessions …). An entry ending in `\` allows a namespace.
 */
final class CallerGuard
{
    /** Classes of the guarded entry points themselves, skipped when looking for the caller. */
    private const array INTERNAL = [TenantContext::class, SystemAccess::class, self::class];

    /**
     * Returns the calling class, or throws when it is not allowed.
     */
    public static function assertAllowed(string $what): string
    {
        $caller = self::caller();
        if ($caller === null || ! self::allowed($caller)) {
            throw new SystemAccessDenied(sprintf('%s is not allowed from %s; add it to tenancy.system_callers after review', $what, $caller ?? 'code outside a class'));
        }

        return $caller;
    }

    public static function allowed(string $class): bool
    {
        /** @var list<string> $allowed */
        $allowed = config('tenancy.system_callers', []);
        foreach ($allowed as $entry) {
            if ($class === $entry || (str_ends_with($entry, '\\') && str_starts_with($class, $entry))) {
                return true;
            }
        }

        return false;
    }

    private static function caller(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            $class = $frame['class'] ?? null;
            if ($class !== null && in_array($class, self::INTERNAL, true)) {
                continue;
            }

            // The first frame outside the guarded classes: its class is the caller (null for plain functions).
            return $class;
        }

        return null;
    }
}
