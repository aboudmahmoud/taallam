<?php

declare(strict_types=1);

namespace App\Platform\Jobs;

/** Outcome of a job: an optional generated file and an optional JSON-able result document. */
final readonly class JobOutcome
{
    public function __construct(public ?string $resultFileId = null, public mixed $result = null) {}
}
