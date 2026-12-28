<?php

declare(strict_types=1);

namespace App\Modules\Addons\Certificates\Http\Controllers;

use App\Modules\Addons\Certificates\CertificateService;
use App\Platform\Http\Binding;
use App\Platform\Http\Problems\MalformedBodyProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** M34 certificates (Kotlin `CertificateController` and `PublicCertificateController`). */
final readonly class CertificateController
{
    public const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function __construct(private CertificateService $service) {}

    public function list(Request $request): JsonResponse
    {
        $holder = $request->query('holderId');
        if ($holder !== null && ! is_string($holder)) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->list($holder === null ? null : Binding::uuid($holder)));
    }

    public function issue(Request $request): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['templateId'], $b['recipientIds'])) {
            throw new MalformedBodyProblem;
        }
        $fields = [];
        foreach (isset($b['fields']) ? Binding::object($b['fields']) : [] as $k => $v) {
            $fields[(string) $k] = Binding::string($v);
        }
        $job = $this->service->issue(Binding::uuid($b['templateId']), array_map(Binding::uuid(...), Binding::list($b['recipientIds'])), $fields);

        return response()->json($job, 202, ['Location' => "/api/v1/jobs/{$job->id}"], self::JSON);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['reason'])) {
            throw new MalformedBodyProblem;
        }

        return self::json($this->service->revoke(Binding::uuid($id), Binding::string($b['reason'])));
    }

    public function templates(): JsonResponse
    {
        return self::json($this->service->templates());
    }

    public function createTemplate(Request $request): JsonResponse
    {
        return self::json($this->service->saveTemplate(null, self::template($request)), 201);
    }

    public function updateTemplate(Request $request, string $id): JsonResponse
    {
        return self::json($this->service->saveTemplate(Binding::uuid($id), self::template($request)));
    }

    public function deleteTemplate(string $id): Response
    {
        $this->service->deleteTemplate(Binding::uuid($id));

        return response()->noContent();
    }

    /** Anyone holding a certificate can check it. It works even if the institution later switches the add-on off. */
    public function verify(string $code): JsonResponse
    {
        return self::json($this->service->verify($code));
    }

    /** @return array{title: array{ar: string, en: string|null}, body: string, locale: string|null, signatory: string|null} */
    private static function template(Request $request): array
    {
        $b = Binding::object($request->json()->all());
        if (! isset($b['title'], $b['body'])) {
            throw new MalformedBodyProblem;
        }

        return [
            'title' => Binding::text($b['title']), 'body' => Binding::string($b['body']), 'locale' => Binding::optionalString($b['locale'] ?? null),
            'signatory' => Binding::optionalString($b['signatory'] ?? null),
        ];
    }

    private static function json(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [], self::JSON);
    }
}
