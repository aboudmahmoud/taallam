<?php

declare(strict_types=1);

namespace App\Platform\Jobs;

use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Queue\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queue job that runs {@see JobWork} for a job record, in the tenant and identity of the user
 * who started it (TenantAware) and keeps the record up to date:
 * QUEUED → RUNNING → SUCCEEDED (progress 100, result) | FAILED (error problem).
 * Not retried, as in Kotlin: a failure is reported to the client, which starts a new job.
 */
#[Tries(1)]
final class RunJobWork implements ShouldQueue
{
    use Queueable;
    use TenantAware;

    public function __construct(public readonly string $jobId, public readonly string $kind, public readonly JobWork $work) {}

    public function handle(JobService $jobs): void
    {
        $jobs->markRunning($this->jobId);
        try {
            $outcome = $this->work->run($jobs->progressFor($this->jobId));
            $jobs->markSucceeded($this->jobId, $outcome);
        } catch (Throwable $e) {
            Log::error("Job {$this->jobId} ({$this->kind}) failed", ['exception' => $e]);
            $jobs->markFailed($this->jobId, $e instanceof DomainProblem
                ? ['status' => 422, 'code' => $e->problemCode(), 'detail' => $e->getMessage()]
                : ['status' => 422, 'code' => 'job-failed', 'detail' => 'The job failed']);
        }
    }
}
