<?php

declare(strict_types=1);

namespace App\Modules\Documents;

use App\Modules\Documents\Api\BuiltInPage;
use App\Modules\Documents\Api\DocumentKind;
use App\Modules\Documents\Templates\TemplateService;

/**
 * Document templates (M35) for other modules (Kotlin `DocumentTemplatesApi`): a module describes the document as data
 * and as its built-in page; the institution's default template for the kind and language is used when there is one.
 */
final readonly class DocumentTemplatesApi
{
    public function __construct(private TemplateService $templates) {}

    public function hasTemplate(DocumentKind $kind, string $lang): bool
    {
        return $this->templates->hasTemplate($kind, $lang);
    }

    /**
     * The page to print with {@see DocumentsApi::renderPdf()}: $copies holds the template fields of each copy (one per
     * exam variant, hall or student), each on a new page. `school`, `primaryColor`, `logo` and `date` are added.
     *
     * @param  list<array<string, mixed>>  $copies
     */
    public function page(DocumentKind $kind, string $title, string $lang, BuiltInPage $builtIn, array $copies): string
    {
        return $this->templates->page($kind, $title, $lang, $builtIn, $copies);
    }
}
