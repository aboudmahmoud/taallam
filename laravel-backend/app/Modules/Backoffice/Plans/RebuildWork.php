<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Plans;

use App\Modules\Analytics\AnalyticsApi;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/** The `platform.rebuild` job: replays the analytics events of the institutions, one after another. */
final readonly class RebuildWork implements JobWork
{
    /** @param list<string> $tenantIds */
    public function __construct(private array $tenantIds) {}

    public function run(JobProgress $progress): JobOutcome
    {
        $analytics = resolve(AnalyticsApi::class);
        $events = 0;
        foreach ($this->tenantIds as $i => $id) {
            $events += $analytics->rebuild($id, static function (int $_): void {});
            $progress->update(intdiv(100 * ($i + 1), max(1, count($this->tenantIds))));
        }

        return new JobOutcome(null, ['events' => $events]);
    }
}
