<?php

declare(strict_types=1);

namespace App\Modules\Addons\Forms\Http\Controllers;

use App\Modules\Addons\Forms\FormService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/** M34 forms and surveys (Kotlin `FormController`). */
final readonly class FormController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(private FormService $service) {}

    public function list(): JsonResponse
    {
        return self::json($this->service->list());
    }

    public function create(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['title'], $b['fields'])) {
            throw new MalformedBodyProblem;
        }
        $fields = array_map(static function (mixed $f): array {
            $f = Binding::object($f);
            if (! isset($f['key'], $f['type'], $f['label'])) {
                throw new MalformedBodyProblem;
            }

            return [
                'key' => Binding::string($f['key']), 'type' => Binding::string($f['type']), 'label' => Binding::text($f['label']),
                'required' => Binding::optionalBool($f['required'] ?? null) ?? false,
                'options' => array_map(Binding::text(...), isset($f['options']) ? Binding::list($f['options']) : []),
                'weightKey' => Binding::optionalString($f['weightKey'] ?? null),
            ];
        }, Binding::list($b['fields']));

        return self::json($this->service->create([
            'kind' => Binding::optionalString($b['kind'] ?? null), 'title' => Binding::text($b['title']), 'anonymous' => Binding::optionalBool($b['anonymous'] ?? null) ?? false,
            'audience' => array_map(Binding::string(...), isset($b['audience']) ? Binding::list($b['audience']) : []),
            'opensAt' => Binding::optionalInstant($b['opensAt'] ?? null), 'closesAt' => Binding::optionalInstant($b['closesAt'] ?? null), 'fields' => $fields,
        ]), 201);
    }

    public function close(string $id): JsonResponse
    {
        return self::json($this->service->close(Binding::uuid($id)));
    }

    /** Answers need `addons:forms:manage` (checked in the service): seeing a form does not mean seeing what others wrote. */
    public function responses(Request $request, string $id): BaseResponse
    {
        $format = $request->query('format') ?? 'JSON';
        if (! is_string($format)) {
            throw new MalformedBodyProblem;
        }
        [$form, $report] = $this->service->report(Binding::uuid($id));
        $file = static fn (string $bytes, string $type, string $name): Response => new Response($bytes, 200, [
            'Content-Type' => $type, 'Content-Disposition' => "attachment; filename=\"{$name}\"", 'Cache-Control' => 'no-store',
        ]);

        return match ($format) {
            'JSON' => self::json(['columns' => $report['columns'], 'rows' => $report['rows'], 'totals' => (object) $report['totals'], 'currency' => $report['currency']]),
            'XLSX' => $file($this->service->xlsx($form, $report), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'responses.xlsx'),
            'PDF' => $file($this->service->pdf($form, $report), 'application/pdf', 'responses.pdf'),
            default => throw new DomainProblem('unsupported-format', "Format {$format} is not available for form responses"),
        };
    }

    public function submit(Request $request, string $id): Response
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['answers']) || ! is_array($b['answers']) || array_is_list($b['answers']) && $b['answers'] !== []) {
            throw new MalformedBodyProblem;
        }
        $this->service->submit(Binding::uuid($id), $b['answers']);

        return response('', 201);
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
