<?php

declare(strict_types=1);

namespace App\Platform\Jobs;

use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Support\Str;

/**
 * Long work outside the request (Kotlin `JobService`). The record is persisted so clients poll
 * `GET /api/v1/jobs/{id}`; the work runs on the queue in the caller's tenant and identity.
 * Running work refreshes `updated_at` on every progress report; a QUEUED/RUNNING job silent
 * for {@see self::STALE_MINUTES} (its worker stopped) is reported as FAILED `interrupted`.
 */
final readonly class JobService
{
    public const int STALE_MINUTES = 10;

    private const string TABLE = 'platform_job';

    public function __construct(private TenantContext $context) {}

    public function start(string $kind, JobWork $work): JobView
    {
        $context = $this->context->require();
        $context->requireTenant();
        $id = (string) Str::uuid7();
        $now = Instant::toDb(Instant::now());

        TenantDB::insert(self::TABLE, [
            'id' => $id,
            'kind' => $kind,
            'status' => JobStatus::Queued->value,
            'progress' => 0,
            'created_by' => $context->userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        dispatch(new RunJobWork($id, $kind, $work));

        return new JobView($id, $kind, JobStatus::Queued, 0, createdBy: $context->userId);
    }

    public function get(string $id): JobView
    {
        $row = TenantDB::table(self::TABLE)->where('id', $id)->first();
        if ($row === null) {
            throw new NotFoundProblem('Job', $id);
        }

        $status = JobStatus::from((string) $row->status);
        $error = self::decode($row->error);
        $stale = Instant::now()->modify('-'.self::STALE_MINUTES.' minutes');
        if (in_array($status, [JobStatus::Queued, JobStatus::Running], true) && Instant::fromDb((string) $row->updated_at) < $stale) {
            $status = JobStatus::Failed;
            $error = ['status' => 500, 'code' => 'interrupted', 'detail' => 'The job was interrupted'];
        }

        return new JobView(
            id: (string) $row->id,
            kind: (string) $row->kind,
            status: $status,
            progress: (int) $row->progress,
            resultFileId: $row->result_file_id === null ? null : (string) $row->result_file_id,
            error: $error,
            result: self::decode($row->result),
            createdBy: $row->created_by === null ? null : (string) $row->created_by,
        );
    }

    public function progressFor(string $id): JobProgress
    {
        return new readonly class($this, $id) implements JobProgress
        {
            public function __construct(private JobService $jobs, private string $id) {}

            public function jobId(): string
            {
                return $this->id;
            }

            public function update(int $percent): void
            {
                $this->jobs->setProgress($this->id, $percent);
            }
        };
    }

    public function setProgress(string $id, int $percent): void
    {
        $this->set($id, ['progress' => max(0, min(99, $percent))]);
    }

    public function markRunning(string $id): void
    {
        $this->set($id, ['status' => JobStatus::Running->value]);
    }

    public function markSucceeded(string $id, JobOutcome $outcome): void
    {
        $this->set($id, [
            'status' => JobStatus::Succeeded->value,
            'progress' => 100,
            'result_file_id' => $outcome->resultFileId,
            'result' => $outcome->result === null ? null : json_encode($outcome->result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /** @param array<string, mixed> $error */
    public function markFailed(string $id, array $error): void
    {
        $this->set($id, ['status' => JobStatus::Failed->value, 'error' => json_encode($error, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    }

    /** @param array<string, mixed> $values */
    private function set(string $id, array $values): void
    {
        TenantDB::table(self::TABLE)->where('id', $id)->update([...$values, 'updated_at' => Instant::toDb(Instant::now())]);
    }

    /** @return array<string, mixed>|null */
    private static function decode(mixed $json): ?array
    {
        if (! is_string($json)) {
            return null;
        }
        $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($value) ? $value : null;
    }
}
