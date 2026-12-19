<?php

declare(strict_types=1);

namespace App\Modules\Assessment\Printing;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/**
 * The `assessment.print` job: renders the printout and stores it as a generated file.
 *
 * @phpstan-import-type PrintRequest from ExamPrinting
 */
final readonly class PrintWork implements JobWork
{
    /** @param PrintRequest $request */
    public function __construct(private string $examId, private array $request) {}

    public function run(JobProgress $progress): JobOutcome
    {
        $progress->update(10);
        $fileId = resolve(ExamPrinting::class)->render($this->examId, $this->request);
        $progress->update(90);

        return new JobOutcome($fileId, ['pages' => null, 'document' => $this->request['document']]);
    }
}
