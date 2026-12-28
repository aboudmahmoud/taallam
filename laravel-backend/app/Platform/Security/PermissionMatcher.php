<?php

declare(strict_types=1);

namespace App\Platform\Security;

/**
 * Permission grants with wildcards (Kotlin `PermissionMatcher`): a trailing `*` matches the
 * rest (`*`, `grading:*`, `grading:mark:*`); a `*` in the middle matches exactly one segment
 * (`academic:*:view`). Platform permissions (`platform:…`) are never covered by a grant that
 * is not itself `platform:…`: an institution's owner is not a platform operator.
 */
final class PermissionMatcher
{
    public static function matches(string $granted, string $required): bool
    {
        if ($granted === $required) {
            return true;
        }
        if (str_starts_with($required, 'platform:') && ! str_starts_with($granted, 'platform:')) {
            return false;
        }
        if ($granted === '*') {
            return true;
        }

        $g = explode(':', $granted);
        $r = explode(':', $required);
        $last = count($g) - 1;
        foreach ($g as $i => $segment) {
            if ($segment === '*' && $i === $last) {
                return count($r) > $i;
            }
            if ($i >= count($r)) {
                return false;
            }
            if ($segment !== '*' && $segment !== $r[$i]) {
                return false;
            }
        }

        return count($g) === count($r);
    }

    /** @param iterable<string> $granted */
    public static function anyMatches(iterable $granted, string $required): bool
    {
        foreach ($granted as $grant) {
            if (self::matches($grant, $required)) {
                return true;
            }
        }

        return false;
    }
}
