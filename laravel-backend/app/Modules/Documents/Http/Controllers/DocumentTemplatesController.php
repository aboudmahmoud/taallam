<?php

declare(strict_types=1);

namespace App\Modules\Documents\Http\Controllers;

use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Models\DocumentTemplate;
use App\Modules\Documents\Templates\TemplateService;
use App\Platform\Http\Binding;
use App\Platform\Versioning\Versioning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Document templates (Kotlin `DocumentTemplatesController`).
 *
 * @phpstan-import-type TemplateInput from TemplateService
 */
final readonly class DocumentTemplatesController
{
    public function __construct(private TemplateService $templates) {}

    /** @return list<array<string, mixed>> */
    public function index(Request $request): array
    {
        $kind = $request->query('kind');

        return array_map(self::view(...), $this->templates->list($kind === null ? null : self::kind($kind)));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json(self::view($this->templates->create(self::input($request))), 201);
    }

    /** @return list<array<string, mixed>> */
    public function kinds(): array
    {
        return $this->templates->kinds();
    }

    public function previewDraft(Request $request): Response
    {
        return self::pdf($this->templates->preview(self::input($request), []));
    }

    /** @return array<string, mixed> */
    public function show(string $id): array
    {
        return self::view($this->templates->get(Binding::uuid($id)));
    }

    /** @return array<string, mixed> */
    public function update(Request $request, string $id): array
    {
        return self::view($this->templates->update(Binding::uuid($id), self::input($request), Versioning::expected($request)));
    }

    public function destroy(string $id): Response
    {
        $this->templates->delete(Binding::uuid($id));

        return response()->noContent();
    }

    public function preview(Request $request, string $id): Response
    {
        $t = $this->templates->get(Binding::uuid($id));
        $data = $request->getContent() === '' ? [] : Binding::object($request->json()->all());

        return self::pdf($this->templates->preview([
            'kind' => self::kind($t->kind), 'name' => $t->name, 'locale' => $t->locale, 'html' => $t->html, 'css' => $t->css, 'isDefault' => $t->is_default,
        ], $data));
    }

    /** @return TemplateInput */
    private static function input(Request $request): array
    {
        $b = Binding::object($request->json()->all());

        return [
            'kind' => self::kind($b['kind'] ?? null), 'name' => Binding::optionalString($b['name'] ?? null), 'locale' => Binding::string($b['locale'] ?? null),
            'html' => Binding::string($b['html'] ?? null), 'css' => Binding::optionalString($b['css'] ?? null), 'isDefault' => Binding::optionalBool($b['isDefault'] ?? null),
        ];
    }

    private static function kind(mixed $value): DocumentKind
    {
        return DocumentKind::from(Binding::enum($value, array_map(static fn (DocumentKind $k): string => $k->value, DocumentKind::cases())));
    }

    /** @return array<string, mixed> contract `DocumentTemplate` */
    private static function view(DocumentTemplate $t): array
    {
        return [
            'id' => $t->id, 'kind' => $t->kind, 'name' => $t->name, 'locale' => $t->locale, 'html' => $t->html, 'css' => $t->css,
            'isDefault' => $t->is_default, 'templateVersion' => $t->version,
        ];
    }

    private static function pdf(string $bytes): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store']);
    }
}
