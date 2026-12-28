<?php

declare(strict_types=1);

namespace App\Modules\Documents\Engine;

/** Prints one self-contained HTML page to PDF (Kotlin `PdfEngine`). */
interface PdfEngine
{
    public function print(string $html): string;

    /** A PNG of the first page, at the page's CSS size (Gotenberg's screenshot route). */
    public function screenshot(string $html, int $widthPx, int $heightPx): string;

    /**
     * One PDF of all pages of $pdfs, in order (a class's report cards printed in one job).
     *
     * @param  non-empty-list<string>  $pdfs
     */
    public function merge(array $pdfs): string;
}
