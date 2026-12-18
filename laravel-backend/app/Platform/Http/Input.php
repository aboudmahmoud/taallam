<?php

declare(strict_types=1);

namespace App\Platform\Http;

/** Typed reads of validated request bodies. */
final class Input
{
    /** @param array<array-key, mixed> $body */
    public static function string(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
