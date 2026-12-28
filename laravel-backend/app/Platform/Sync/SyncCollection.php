<?php

declare(strict_types=1);

namespace App\Platform\Sync;

/**
 * A collection devices pull for offline use (ADR-0006 §6.1). Each implementation applies the caller's data scope.
 * Modules tag implementations with {@see self::TAG}.
 */
interface SyncCollection
{
    public const string TAG = 'sync.collections';

    public function name(): string;

    /** Permission required to pull, or null when any signed-in user may (the collection then filters to the caller's own data). */
    public function permission(): ?string;

    public function pull(?string $since, int $limit): SyncPage;
}
