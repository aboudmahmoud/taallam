<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Api;

/**
 * Implemented by the platform console (back office), which owns the figures of the `platform` dashboard (Kotlin
 * `PlatformFigures`).
 */
interface PlatformFigures
{
    /**
     * Throws a not-found problem unless the caller is a platform operator.
     *
     * @return list<array{key: string, title: array{ar: string, en: string|null}, value: int, unit: string}>
     */
    public function figures(): array;
}
