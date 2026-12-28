<?php

declare(strict_types=1);

namespace Tests\Support\Documents;

use App\Modules\Documents\Engine\PdfEngine;

/**
 * Stands in for Gotenberg (not available on development machines): records each page and answers bytes that start like
 * the real thing, followed by the page, so tests can check what would have been printed. Real PDFs are checked in CI.
 */
final class FakePdfEngine implements PdfEngine
{
    /** @var list<string> */
    public array $printed = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(PdfEngine::class, $fake);

        return $fake;
    }

    public function print(string $html): string
    {
        $this->printed[] = $html;

        return "%PDF-1.7\n%fake\n".$html;
    }

    public function screenshot(string $html, int $widthPx, int $heightPx): string
    {
        $this->printed[] = $html;

        return "\x89PNG\r\n\x1a\n{$widthPx}x{$heightPx}\n".$html;
    }

    /** @var list<list<string>> */
    public array $merged = [];

    /** Answers the parts one after another under one header, so tests can see which documents were joined and in what order. */
    public function merge(array $pdfs): string
    {
        $this->merged[] = $pdfs;

        return "%PDF-1.7\n%fake-merge\n".implode("\n%%next\n", $pdfs);
    }

    public function last(): string
    {
        return $this->printed[count($this->printed) - 1] ?? '';
    }
}
