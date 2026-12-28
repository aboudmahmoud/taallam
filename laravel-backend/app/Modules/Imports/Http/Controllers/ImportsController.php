<?php

declare(strict_types=1);

namespace App\Modules\Imports\Http\Controllers;

use App\Modules\Imports\Engine\ImportEngine;
use App\Modules\Imports\Sheets\TemplateWriter;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Jobs\JobView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Imports (Kotlin `ImportsController`). */
final readonly class ImportsController
{
    public function __construct(private ImportEngine $engine) {}

    public function start(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        $fileId = Binding::uuid($b['fileId'] ?? null);
        $dryRun = Binding::optionalBool($b['dryRun'] ?? null) ?? true;
        $options = ($b['options'] ?? null) === null ? [] : Binding::object($b['options']);
        $entity = Binding::optionalString($b['entity'] ?? null) ?? throw new DomainProblem('entity-required', 'entity is required');

        return self::accepted($this->engine->start($entity, $fileId, $dryRun, $options));
    }

    public function template(Request $request, string $entity): Response
    {
        $locale = $request->query('locale');
        $bytes = TemplateWriter::write($this->engine->handler($entity)->columns(), is_string($locale) ? $locale : 'ar');

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.strtolower($entity).'-template.xlsx"',
        ]);
    }

    /** @return array<string, mixed> */
    public function report(string $id): array
    {
        return $this->engine->report(Binding::uuid($id));
    }

    public function commit(Request $request, string $id): JsonResponse
    {
        $b = $request->getContent() === '' ? [] : Binding::object($request->json()->all());

        return self::accepted($this->engine->commit(Binding::uuid($id), Binding::optionalBool($b['skipInvalidRows'] ?? null) ?? true));
    }

    private static function accepted(JobView $job): JsonResponse
    {
        return response()->json($job, 202)->header('Location', "/api/v1/jobs/{$job->id}");
    }
}
