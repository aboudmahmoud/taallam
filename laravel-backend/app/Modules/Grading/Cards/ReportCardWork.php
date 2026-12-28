<?php

declare(strict_types=1);

namespace App\Modules\Grading\Cards;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;
use Carbon\CarbonImmutable;

/** The `grading.report-cards` job: one report card per student, each in its own transaction. */
final readonly class ReportCardWork implements JobWork
{
    /** @param list<string> $students */
    public function __construct(private array $students, private string $periodId, private string $locale, private string $releaseAt) {}

    public function run(JobProgress $progress): JobOutcome
    {
        $done = resolve(ReportCardService::class)->issueAll($this->students, $this->periodId, $this->locale, CarbonImmutable::parse($this->releaseAt)->utc(), $progress->update(...));

        return new JobOutcome(null, ['issued' => $done]);
    }
}
