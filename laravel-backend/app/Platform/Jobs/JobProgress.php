<?php

declare(strict_types=1);

namespace App\Platform\Jobs;

/** Handed to running work: its own job id, and a way to report progress (0–99). */
interface JobProgress
{
    public function jobId(): string;

    public function update(int $percent): void;
}
