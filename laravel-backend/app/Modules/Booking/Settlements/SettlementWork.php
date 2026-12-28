<?php

declare(strict_types=1);

namespace App\Modules\Booking\Settlements;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/** The `tutoring.settlements` job: computes a month's teacher settlements. */
final readonly class SettlementWork implements JobWork
{
    /** @param list<string>|null $branches */
    public function __construct(private string $month, private ?array $branches) {}

    public function run(JobProgress $progress): JobOutcome
    {
        return new JobOutcome(null, ['settlements' => resolve(SettlementService::class)->generate($this->month, $this->branches)]);
    }
}
