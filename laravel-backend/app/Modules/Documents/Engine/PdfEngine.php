<?php

declare(strict_types=1);

namespace App\Modules\Documents\Engine;

/** Prints one self-contained HTML page to PDF (Kotlin `PdfEngine`). */
interface PdfEngine
{
    public function print(string $html): string;

    /** A PNG of the first page, at the page's CSS size (Gotenberg's screenshot route). */
    public function screenshot(string $html, int $widthPx, int $heightPx): string;
}
