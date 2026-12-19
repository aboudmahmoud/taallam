<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Projections;

use App\Modules\Analytics\Warnings\EarlyWarnings;
use App\Platform\Cache\ResultCache;
use App\Platform\Http\Problems\ForbiddenProblem;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Outbox\OutboxReplay;
use App\Platform\Tenancy\AccessScope;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Rebuilds a tenant's read models by replaying its events from the outbox, in order, through the projector (Kotlin
 * `AnalyticsRebuild`). Allow-listed in `tenancy.system_callers`: the facts and the outbox are read as the tenant's system.
 */
final readonly class AnalyticsRebuild
{
    public function __construct(
        private AnalyticsProjector $projector,
        private OutboxReplay $outbox,
        private SystemAccess $system,
        private TenantContext $context,
        private JobService $jobs,
        private EarlyWarnings $warnings,
        private ResultCache $cache,
    ) {}

    /** The `analytics.rebuild` job, for a tenant-wide role. */
    public function start(): JobView
    {
        $ctx = $this->context->require();
        if (! in_array($ctx->scope->kind, [AccessScope::TENANT, AccessScope::PLATFORM], true)) {
            throw new ForbiddenProblem('tenant-scope-required', 'Only a tenant-wide role rebuilds analytics');
        }

        return $this->jobs->start('analytics.rebuild', new RebuildWork($ctx->requireTenant()));
    }

    /**
     * Deletes the facts and replays every analytics event of the tenant; returns how many events were applied.
     *
     * @param  Closure(int): void  $progress
     */
    public function rebuild(string $tenantId, Closure $progress): int
    {
        $this->system->asSystem($tenantId, 'analytics rebuild', static fn () => TenantDB::transaction(static function (): void {
            foreach (AnalyticsProjector::FACT_TABLES as $table) {
                TenantDB::table($table)->delete();
            }
        }));
        $total = $this->outbox->count($tenantId, AnalyticsProjector::EVENTS);
        $after = null;
        $done = 0;
        while (true) {
            $page = $this->outbox->page($tenantId, AnalyticsProjector::EVENTS, $after);
            if ($page === []) {
                break;
            }
            $this->system->asSystem($tenantId, 'analytics rebuild', fn () => TenantDB::transaction(function () use ($page): void {
                foreach ($page as $m) {
                    $this->projector->apply($m);
                }
            }));
            $done += count($page);
            $after = $page[count($page) - 1];
            if ($total > 0) {
                $progress(min(90, intdiv(90 * $done, $total)));
            }
        }
        $this->system->asSystem($tenantId, 'analytics rebuild', $this->warnings->evaluateAll(...));
        $this->cache->clear($tenantId);
        Log::info("Analytics rebuilt for tenant {$tenantId} from {$done} events");

        return $done;
    }
}
