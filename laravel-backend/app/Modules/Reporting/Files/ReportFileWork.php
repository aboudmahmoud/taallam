<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Files;

use App\Modules\Reporting\Engine\ReportSpec;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/** The `common.export` and `common.report` jobs: one table as a file, for the person who asked. */
final readonly class ReportFileWork implements JobWork
{
    /** @param  array<string, mixed>  $spec */
    public function __construct(private string $title, private array $spec, private string $format) {}

    public function run(JobProgress $progress): JobOutcome
    {
        return resolve(ReportFiles::class)->produce($this->title, ReportSpec::fromJson($this->spec), $this->format, $progress->update(...));
    }
}
