<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

/**
 * Canonical permission codes shown in the role editor (Kotlin `PermissionCatalog`, read from the
 * same permissions.txt). Kept in sync with the x-permission values of the OpenAPI contract.
 */
final class PermissionCatalog
{
    /** @var list<string>|null */
    private static ?array $all = null;

    /** @return list<string> */
    public static function all(): array
    {
        if (self::$all === null) {
            $lines = file(resource_path('identity/permissions.txt'), FILE_IGNORE_NEW_LINES) ?: [];
            $lines = array_map(trim(...), $lines);
            self::$all = array_values(array_filter($lines, static fn (string $l): bool => $l !== '' && ! str_starts_with($l, '#')));
        }

        return self::$all;
    }
}
