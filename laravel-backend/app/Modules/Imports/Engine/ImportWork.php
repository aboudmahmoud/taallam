<?php

declare(strict_types=1);

namespace App\Modules\Imports\Engine;

use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobWork;

/** The queued body of an import run. */
final readonly class ImportWork implements JobWork
{
    /** @param array<string, mixed> $options */
    public function __construct(
        public string $entity,
        public string $fileId,
        public string $mime,
        public bool $dryRun,
        public bool $skipInvalid,
        public array $options,
    ) {}

    public function run(JobProgress $progress): JobOutcome
    {
        return resolve(ImportEngine::class)->execute($this, $progress);
    }
}
