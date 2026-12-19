<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Projections;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/** The `analytics.rebuild` job. */
final readonly class RebuildWork implements JobWork
{
    public function __construct(private string $tenantId) {}

    public function run(JobProgress $progress): JobOutcome
    {
        return new JobOutcome(result: ['events' => resolve(AnalyticsRebuild::class)->rebuild($this->tenantId, $progress->update(...))]);
    }
}
