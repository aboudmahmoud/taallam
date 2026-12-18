<?php

declare(strict_types=1);

namespace App\Platform\Jobs;

/**
 * The long work behind a job record (imports, exports, rollover …). Instances are queued, so
 * they hold only serialisable data (ids, options); services are resolved in run().
 */
interface JobWork
{
    public function run(JobProgress $progress): JobOutcome;
}
