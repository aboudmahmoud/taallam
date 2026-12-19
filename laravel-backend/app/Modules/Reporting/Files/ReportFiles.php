<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Files;

use App\Modules\Documents\Api\RendererUnavailable;
use App\Modules\Documents\DocumentsApi;
use App\Modules\Files\Api\FilePurpose;
use App\Modules\Files\Api\StoredFile;
use App\Modules\Files\FilesApi;
use App\Modules\Reporting\Engine\ReportEngine;
use App\Modules\Reporting\Engine\ReportSpec;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Jobs\JobOutcome;
use App\Platform\Jobs\JobService;
use App\Platform\Jobs\JobView;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Builds report files in the background, in the caller's own scope, and keeps a record of who took what out (Kotlin
 * `ReportFiles`).
 *
 * @phpstan-import-type Table from ReportEngine
 */
final readonly class ReportFiles
{
    public const int PDF_ROWS = 5_000;

    public const array FORMATS = ['XLSX' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], 'CSV' => ['csv', 'text/csv'], 'PDF' => ['pdf', 'application/pdf']];

    public function __construct(
        private ReportEngine $engine,
        private DocumentsApi $documents,
        private FilesApi $files,
        private JobService $jobs,
        private AuditTrail $audit,
        private TenantContext $context,
    ) {}

    public static function format(?string $s): string
    {
        $f = strtoupper($s ?? '');
        if (! isset(self::FORMATS[$f])) {
            throw new DomainProblem('unsupported-format', 'Format is XLSX, CSV or PDF');
        }

        return $f;
    }

    public function start(string $jobKind, string $title, ReportSpec $spec, string $format): JobView
    {
        $this->engine->validate($spec);
        if ($format === 'PDF' && ! $this->documents->available()) {
            throw new RendererUnavailable;
        }

        return $this->jobs->start($jobKind, new ReportFileWork($title, $spec->json(), $format));
    }

    /** @param  Closure(int): void  $progress */
    public function produce(string $title, ReportSpec $spec, string $format, Closure $progress): JobOutcome
    {
        $english = $this->context->require()->locale === 'en';
        $table = TenantDB::transaction(fn (): array => $this->engine->run($spec));
        $progress(50);
        $bytes = match ($format) {
            'CSV' => TableWriter::csv($table, $english),
            'XLSX' => TableWriter::xlsx($title, $table, $english),
            default => $this->pdf($title, $table, $english),
        };
        $progress(90);
        [$extension, $mime] = self::FORMATS[$format];
        $name = $spec->source.'-'.CarbonImmutable::instance(Instant::now())->utc()->format('Ymd-His').'.'.$extension;
        $file = TenantDB::transaction(function () use ($name, $mime, $bytes, $spec, $format, $table): StoredFile {
            $f = $this->files->store($name, $mime, FilePurpose::Generated, $bytes);
            $this->audit->record('common.export', 'File', $f->id, after: [
                'source' => $spec->source, 'format' => $format, 'rows' => count($table['rows']), 'columns' => $spec->keys(),
                'filters' => array_map(static fn (array $f): string => "{$f['field']} {$f['op']}", $spec->filters),
            ]);

            return $f;
        });

        return new JobOutcome($file->id, ['rows' => count($table['rows']), 'fileName' => $file->fileName]);
    }

    /** @param  Table  $table */
    private function pdf(string $title, array $table, bool $english): string
    {
        if (count($table['rows']) > self::PDF_ROWS) {
            throw new DomainProblem('report-too-large', 'A PDF holds at most '.self::PDF_ROWS.' rows; use Excel or narrow the filters', ['maxRows' => self::PDF_ROWS]);
        }

        return $this->documents->renderPdf($this->documents->page($title, $english ? 'en' : 'ar', TableWriter::html($title, $table, $english), TableWriter::CSS,
            landscape: count($table['columns']) > 5));
    }
}
