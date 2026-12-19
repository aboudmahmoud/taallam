<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Modules\Analytics\Projections\AnalyticsRebuild;
use Closure;

/** What other modules may ask of analytics (Kotlin `AnalyticsApi`). */
final readonly class AnalyticsApi
{
    public function __construct(private AnalyticsRebuild $rebuild) {}

    /**
     * Rebuilds a tenant's read models from its events; returns how many events were applied.
     *
     * @param  Closure(int): void  $progress
     */
    public function rebuild(string $tenantId, Closure $progress): int
    {
        return $this->rebuild->rebuild($tenantId, $progress);
    }
}
