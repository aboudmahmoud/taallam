<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use Closure;

/**
 * Records sensitive actions (M35), append-only. Kotlin `AuditTrail`.
 */
interface AuditTrail
{
    /** Tenant id used for platform-level entries that belong to no tenant. */
    public const string NO_TENANT = '00000000-0000-0000-0000-000000000000';

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  string|null  $tenantId  defaults to the tenant of the context, else {@see self::NO_TENANT}
     */
    public function record(string $action, string $entityType, ?string $entityId, ?array $before = null, ?array $after = null, ?string $tenantId = null): void;

    /**
     * Runs $work and writes the events it records together, in one statement when it returns (bulk work such as an
     * import row: a handful of events each). Call it inside the transaction of the work, so the events still commit or
     * roll back with it; if $work throws, its events are dropped with it.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function deferred(Closure $work): mixed;
}
