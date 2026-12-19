<?php

declare(strict_types=1);

namespace App\Modules\Imports\Engine;

use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\FilesApi;
use App\Modules\Imports\Sheets\SheetReader;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\ConflictProblem;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Http\Problems\ProblemException;
use App\Platform\Imports\ImportError;
use App\Platform\Imports\ImportHandler;
use App\Platform\Imports\ImportRowOutcome;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobProgress;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobStatus;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Import framework (R2.6, Kotlin `ImportEngine`): reads xlsx/csv, validates every row with the entity's
 * {@see ImportHandler} (dry run), then commits valid rows one transaction each, so one bad row never loses the others
 * ("partial commit"). With skipInvalidRows=false nothing is written unless every row is valid.
 */
final readonly class ImportEngine
{
    private const string RUNS = 'imports_import_run';

    /** @param iterable<ImportHandler> $handlers */
    public function __construct(private iterable $handlers, private FilesApi $files, private JobService $jobs, private TenantContext $context, private AuditTrail $audit) {}

    public function handler(string $entity): ImportHandler
    {
        foreach ($this->handlers as $h) {
            if ($h->entity() === $entity) {
                return $h;
            }
        }
        throw new DomainProblem('import-not-supported', "Importing {$entity} is not supported");
    }

    /** @param array<string, mixed> $options */
    public function start(string $entity, string $fileId, bool $dryRun, array $options, ?string $sourceRunId = null): JobView
    {
        $handler = $this->handler($entity);
        $file = $this->files->requireOwnReadyFile($fileId, FilePurpose::Import);
        $skipInvalid = is_bool($options['skipInvalidRows'] ?? null) ? $options['skipInvalidRows'] : true;
        // Options are validated up front so an obviously wrong request fails before a job is queued.
        TenantDB::transaction(static fn (): mixed => $handler->open($options));
        $context = $this->context->require();
        $job = $this->jobs->start("import:{$entity}", new ImportWork($entity, $fileId, $file->mime, $dryRun, $skipInvalid, $options));
        TenantDB::insert(self::RUNS, [
            'id' => $job->id, 'entity' => $entity, 'file_id' => $fileId, 'options' => json_encode((object) $options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'dry_run' => $dryRun, 'skip_invalid' => $skipInvalid, 'source_run_id' => $sourceRunId, 'created_by' => $context->userId, 'created_at' => Instant::toDb(Instant::now()),
        ]);

        return $job;
    }

    /** The job body. */
    public function execute(ImportWork $work, JobProgress $progress): JobOutcome
    {
        $handler = $this->handler($work->entity);
        $stream = $this->files->open($work->fileId);
        $bytes = (string) stream_get_contents($stream);
        fclose($stream);
        $rows = SheetReader::read($bytes, $work->mime, $handler->columns());
        $progress->update(5);
        $session = TenantDB::transaction(static fn (): mixed => $handler->open($work->options));
        /** @var list<list<ImportError>> $errors */
        $errors = TenantDB::transaction(static fn (): array => array_map($session->validate(...), $rows));
        $progress->update($work->dryRun ? 95 : 30);
        $invalid = count(array_filter($errors, static fn (array $e): bool => $e !== []));
        $reports = [];
        $committed = 0;
        if ($work->dryRun || (! $work->skipInvalid && $invalid > 0)) {
            foreach ($rows as $i => $row) {
                $reports[] = self::row($row->number, $errors[$i] === [] ? 'VALID' : 'INVALID', $errors[$i], null);
            }
        } else {
            foreach ($rows as $i => $row) {
                if ($errors[$i] !== []) {
                    $reports[] = self::row($row->number, 'INVALID', $errors[$i], null);
                } else {
                    try {
                        // A row's audit events go in one statement, inside the row's transaction.
                        $c = TenantDB::flatTransaction(fn (): mixed => $this->audit->deferred(static fn (): mixed => $session->commit($row)));
                        if ($c->outcome !== ImportRowOutcome::Skipped) {
                            $committed++;
                        }
                        $reports[] = self::row($row->number, $c->outcome->value, [], $c->id);
                    } catch (ProblemException $e) {
                        $reports[] = self::row($row->number, 'INVALID', [new ImportError('', $e->problemCode(), $e->getMessage() !== '' ? $e->getMessage() : $e->problemCode())], null);
                    } catch (Throwable $e) {
                        Log::warning("Import row {$row->number} failed", ['exception' => $e]);
                        $reports[] = self::row($row->number, 'INVALID', [new ImportError('', 'commit-failed', 'The row could not be saved')], null);
                    }
                }
                if ($i % 25 === 0) {
                    $progress->update(30 + intdiv(65 * $i, max(1, count($rows))));
                }
            }
        }
        $bad = count(array_filter($reports, static fn (array $r): bool => $r['status'] === 'INVALID'));

        return new JobOutcome(result: [
            'jobId' => $progress->jobId(), 'entity' => $work->entity, 'dryRun' => $work->dryRun, 'total' => count($rows), 'valid' => count($reports) - $bad,
            'invalid' => $bad, 'committed' => $committed, 'rows' => $reports,
        ]);
    }

    /** Commits a previous dry run: validates again (data may have changed) and writes the valid rows. */
    public function commit(string $runId, bool $skipInvalidRows): JobView
    {
        $run = $this->run($runId);
        if (! $run['dryRun']) {
            throw new DomainProblem('already-committed', 'This run was not a dry run');
        }

        return $this->start($run['entity'], $run['fileId'], false, [...$run['options'], 'skipInvalidRows' => $skipInvalidRows], $runId);
    }

    /** @return array<string, mixed> the ImportReport of a finished run */
    public function report(string $runId): array
    {
        $this->run($runId);
        $job = $this->jobs->get($runId);

        return match ($job->status) {
            JobStatus::Succeeded => is_array($job->result) ? $job->result : throw new ConflictProblem('not-ready', 'Import job without report'),
            JobStatus::Failed => throw new DomainProblem(is_string($job->error['code'] ?? null) ? $job->error['code'] : 'import-failed', is_string($job->error['detail'] ?? null) ? $job->error['detail'] : 'The import failed'),
            default => throw new ConflictProblem('not-ready', "The report is not ready yet (status {$job->status->value})"),
        };
    }

    /** @return array{entity: string, fileId: string, options: array<string, mixed>, dryRun: bool} */
    private function run(string $id): array
    {
        $row = TenantDB::table(self::RUNS)->where('id', $id)->first();
        if ($row === null || $row->created_by !== $this->context->require()->userId) {
            throw new NotFoundProblem('Import', $id);
        }
        $options = json_decode((string) $row->options, true);

        return ['entity' => (string) $row->entity, 'fileId' => (string) $row->file_id, 'options' => is_array($options) ? $options : [], 'dryRun' => (bool) $row->dry_run];
    }

    /**
     * @param  list<ImportError>  $errors
     * @return array{row: int, status: string, errors: list<ImportError>, createdId: string|null}
     */
    private static function row(int $number, string $status, array $errors, ?string $createdId): array
    {
        return ['row' => $number, 'status' => $status, 'errors' => $errors, 'createdId' => $createdId];
    }
}
