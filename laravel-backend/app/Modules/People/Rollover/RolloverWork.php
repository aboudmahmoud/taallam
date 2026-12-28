<?php

declare(strict_types=1);

namespace App\Modules\People\Rollover;

use App\Modules\Academic\Api\RolloverCommand;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/** Queued body of a rollover job: only the year ids and the command are serialised. */
final readonly class RolloverWork implements JobWork
{
    public function __construct(private string $fromYearId, private string $toYearId, private RolloverCommand $command) {}

    public function run(JobProgress $progress): JobOutcome
    {
        return new JobOutcome(result: resolve(RolloverService::class)->run($this->fromYearId, $this->toYearId, $this->command, $progress));
    }
}
