<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Reporting\Engine\ReportEngine;
use App\Modules\Reporting\Engine\ReportSpec;
use App\Modules\Reporting\Files\ReportFiles;
use App\Modules\Reporting\Saved\SavedReports;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use App\Platform\Jobs\JobView;
use App\Platform\Search\SearchHit;
use App\Platform\Search\SearchProvider;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Versioning\Versioning;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use stdClass;

/**
 * M35: global search, general export and the report builder (Kotlin `ReportingController`), all within the caller's
 * permissions and scope.
 *
 * @phpstan-import-type Table from ReportEngine
 */
final readonly class ReportingController
{
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    private const int PREVIEW_ROWS = 100;

    private const int SCREEN_ROWS = 2_000;

    private const array ORDER = ['STUDENT', 'GUARDIAN', 'STAFF', 'CLASS', 'SUBJECT', 'INVOICE', 'RECEIPT', 'CONTENT', 'QUESTION'];

    public function __construct(
        private Container $app,
        private ReportEngine $engine,
        private SavedReports $reports,
        private ReportFiles $files,
        private TenantContext $context,
    ) {}

    /** Each module answers for its own records within the caller's permissions and scope; groups come best match first. */
    public function search(Request $request): JsonResponse
    {
        $q = $request->query('q');
        if (! is_string($q)) {
            throw new DomainProblem('query-too-short', 'Type at least two letters or digits');
        }
        if (mb_strlen(ReportEngine::fold($q)) < 2) {
            throw new DomainProblem('query-too-short', 'Type at least two letters or digits');
        }
        $known = [];
        /** @var SearchProvider $p */
        foreach ($this->app->tagged(SearchProvider::TAG) as $p) {
            foreach ($p->types() as $t) {
                $known[$t] = $p;
            }
        }
        uksort($known, static fn (string $a, string $b): int => array_search($a, self::ORDER, true) <=> array_search($b, self::ORDER, true));
        $types = self::types($request);
        foreach ($types as $t) {
            if (! isset($known[$t])) {
                throw new DomainProblem('unknown-type', "There is nothing of type {$t} to search");
            }
        }
        $limit = $request->query('limit');
        $perType = max(1, min(20, is_numeric($limit) ? (int) $limit : 5));
        $groups = TenantDB::transaction(static function () use ($known, $types, $q, $perType): array {
            $groups = [];
            foreach ($known as $type => $p) {
                if ($types === [] || in_array($type, $types, true)) {
                    $hits = $p->search($type, mb_substr($q, 0, 100), $perType);
                    if ($hits !== []) {
                        $groups[] = $hits;
                    }
                }
            }

            return $groups;
        });
        $best = static fn (array $g): float => array_reduce($g, static fn (float $m, SearchHit $h): float => max($m, $h->score), -INF);
        usort($groups, static fn (array $a, array $b): int => $best($b) <=> $best($a));

        return self::json(array_merge(...$groups));
    }

    public function export(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $format = ReportFiles::format(is_string($b['format'] ?? null) ? $b['format'] : null);
        if (! is_string($b['entity'] ?? null)) {
            throw new MalformedBodyProblem;
        }
        $entity = $b['entity'];
        $source = null;
        foreach ($this->engine->sources() as $s) {
            if ($s['key'] === $entity) {
                $source = $s;
            }
        }
        if ($source === null) {
            throw new DomainProblem('unknown-source', 'There is no such list, or you may not read it', ['field' => 'entity']);
        }
        $columns = is_array($b['columns'] ?? null) && $b['columns'] !== [] ? array_map(Binding::string(...), Binding::list($b['columns']))
            : array_values(array_filter(array_column($source['fields'], 'key'), static fn (string $k): bool => ! str_ends_with($k, ReportEngine::MONTH)));
        $filter = $b['filter'] ?? [];
        $spec = new ReportSpec($entity, array_map(static fn (string $c): array => ['field' => $c, 'aggregation' => null], $columns),
            ReportSpec::filters(is_array($filter) ? $filter : []));
        /** @var array{ar: string, en: string|null} $label */
        $label = $source['label'];

        return self::accepted($this->files->start('common.export', $this->inLocale($label), $spec, $format));
    }

    /** What can be exported: the same lists the report builder reads, for roles that export but do not build reports. */
    public function sources(): JsonResponse
    {
        return self::json($this->engine->sources());
    }

    public function list(): JsonResponse
    {
        return self::json($this->reports->list());
    }

    public function create(Request $request): JsonResponse
    {
        return self::json($this->reports->create(Binding::object($request->json()->all())), 201);
    }

    /** Runs a definition that is not saved, for the builder's live preview. */
    public function preview(Request $request): JsonResponse
    {
        $spec = ReportSpec::fromBody(Binding::object($request->json()->all()));

        return self::json(self::shown(TenantDB::transaction(fn (): array => $this->engine->run($spec)), self::PREVIEW_ROWS));
    }

    public function get(string $id): JsonResponse
    {
        return self::json(TenantDB::transaction(fn (): array => $this->reports->get(Binding::uuid($id))));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return self::json($this->reports->update(Binding::uuid($id), Binding::object($request->json()->all()), Versioning::expected($request)));
    }

    public function delete(string $id): Response
    {
        $this->reports->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function run(Request $request, string $id): JsonResponse
    {
        $f = $request->query('format');
        $format = strtoupper(is_string($f) ? $f : 'JSON');
        $body = $request->getContent() === '' ? [] : $request->json()->all();
        [$name, $spec] = TenantDB::transaction(fn (): array => $this->reports->forRun(Binding::uuid($id), $body));
        if ($format === 'JSON') {
            return self::json(self::shown(TenantDB::transaction(fn (): array => $this->engine->run($spec)), self::SCREEN_ROWS));
        }

        return self::accepted($this->files->start('common.report', $this->inLocale($name), $spec, ReportFiles::format($format)));
    }

    /** @return list<string> */
    private static function types(Request $request): array
    {
        $v = $request->query('types');
        $list = is_array($v) ? $v : (is_string($v) ? explode(',', $v) : []);

        return array_values(array_filter(array_map(static fn (mixed $t): string => is_string($t) ? trim($t) : '', $list), static fn (string $t): bool => $t !== ''));
    }

    /** @param  array{ar: string, en: string|null}  $text */
    private function inLocale(array $text): string
    {
        return $this->context->require()->locale === 'en' ? ($text['en'] ?? $text['ar']) : $text['ar'];
    }

    /**
     * @param  Table  $t
     * @return Table
     */
    private static function shown(array $t, int $max): array
    {
        return count($t['rows']) <= $max ? $t : [...$t, 'rows' => array_slice($t['rows'], 0, $max), 'truncated' => true];
    }

    private static function accepted(JobView $job): JsonResponse
    {
        return response()->json($job, 202)->header('Location', "/api/v1/jobs/{$job->id}");
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        if (is_array($data) && array_key_exists('totals', $data) && $data['totals'] === []) {
            $data['totals'] = new stdClass;
        }

        return response()->json($data, $status, [], self::JSON);
    }
}
