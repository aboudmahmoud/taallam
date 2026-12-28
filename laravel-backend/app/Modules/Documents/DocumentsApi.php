<?php

declare(strict_types=1);

namespace App\Modules\Documents;

use App\Modules\Documents\Api\Html;
use App\Modules\Documents\Api\RendererUnavailable;
use App\Modules\Documents\Engine\PdfEngine;
use Illuminate\Contracts\Container\Container;

/**
 * Public interface of the documents module (Kotlin `DocumentsApi`, M13/M35, ADR-0009). Modules build a document as
 * HTML (with {@see Html} and RichDocHtml) and the module prints it to PDF with headless Chromium: Gotenberg in
 * production, a local Chrome binary in development. Pages never load anything from the network: images arrive inline
 * as data URIs. Without an engine ({@see PdfEngine} unbound) printing answers `renderer-unavailable`.
 */
final class DocumentsApi
{
    /** A second lock besides the escaping: the page can show inline images and fonts, and reach nothing. */
    public const string CSP = "default-src 'none'; img-src data:; font-src data:; style-src 'unsafe-inline'; script-src 'unsafe-inline'";

    public const string FONTS = '"Noto Naskh Arabic", "Amiri", "Segoe UI", Tahoma, Arial, sans-serif';

    private static ?string $katexCss = null;

    private static ?string $katexScript = null;

    public function __construct(private readonly Container $app) {}

    /** Whether a PDF engine is configured. */
    public function available(): bool
    {
        return $this->app->bound(PdfEngine::class);
    }

    /**
     * A complete HTML page: lang/dir set, A4 by default, Arabic-capable fonts, KaTeX rendering of `.math` elements
     * (their `data-latex`) before printing, and page numbers in the bottom margin when $pageNumbers is set.
     */
    public function page(string $title, string $lang, string $body, string $css = '', bool $pageNumbers = true, bool $landscape = false): string
    {
        $dir = $lang === 'ar' ? 'rtl' : 'ltr';
        $fonts = self::FONTS;
        $footer = match (true) {
            ! $pageNumbers => '',
            $lang === 'ar' => '@bottom-center { content: "صفحة " counter(page) " من " counter(pages); font: 9pt '.$fonts.'; }',
            default => '@bottom-center { content: "Page " counter(page) " of " counter(pages); font: 9pt '.$fonts.'; }',
        };
        $size = 'A4'.($landscape ? ' landscape' : '');
        $katexCss = self::katexCss();
        $katexScript = self::katexScript();
        $csp = self::CSP;
        $esc = Html::esc(...);

        return <<<HTML
<!DOCTYPE html>
<html lang="{$esc($lang)}" dir="{$dir}"><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="{$csp}"><title>{$esc($title)}</title>
<style>{$katexCss}</style>
<style>
@page { size: {$size}; margin: 14mm 14mm 16mm 14mm; {$footer} }
html { font-family: {$fonts}; font-size: 11.5pt; line-height: 1.55; color: #000; }
body { margin: 0; }
p { margin: 0 0 4pt; }
.math.display { display: block; text-align: center; margin: 4pt 0; }
.doc-img { max-width: 100%; max-height: 70mm; }
.doc-table { border-collapse: collapse; } .doc-table td, .doc-table th { border: 1px solid #555; padding: 2pt 5pt; }
pre { font-family: Consolas, "Courier New", monospace; white-space: pre-wrap; }
{$css}
</style></head><body>
{$body}
<script>{$katexScript}</script>
<script>
(function () {
  document.querySelectorAll('.math[data-latex]').forEach(function (el) {
    try { katex.render(el.getAttribute('data-latex'), el, { throwOnError: false, displayMode: el.classList.contains('display'), output: 'html' }); } catch (e) {}
  });
  var done = function () { window.status = 'ready'; };
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(done); else done();
})();
</script>
</body></html>
HTML;
    }

    /** Prints a page built with {@see page()} to PDF. */
    public function renderPdf(string $html): string
    {
        return $this->engine()->print($html);
    }

    /**
     * Joins PDFs into one, page by page in order.
     *
     * @param  non-empty-list<string>  $pdfs
     */
    public function mergePdfs(array $pdfs): string
    {
        return $this->engine()->merge($pdfs);
    }

    /** A PNG of the page (the digital ID card), $widthPx × $heightPx CSS pixels. */
    public function renderPng(string $html, int $widthPx, int $heightPx): string
    {
        return $this->engine()->screenshot($html, $widthPx, $heightPx);
    }

    private function engine(): PdfEngine
    {
        if (! $this->available()) {
            throw new RendererUnavailable;
        }

        return $this->app->make(PdfEngine::class);
    }

    /** KaTeX (MIT, vendored under resources/documents/katex) with only its woff2 fonts, inlined as data URIs. */
    private static function katexCss(): string
    {
        if (self::$katexCss === null) {
            $base = resource_path('documents/katex/');
            $css = (string) file_get_contents($base.'katex.min.css');
            $css = (string) preg_replace('/,url\(fonts\/[^)]+\.(?:woff|ttf)\) format\("(?:woff|truetype)"\)/', '', $css);
            self::$katexCss = (string) preg_replace_callback(
                '/url\(fonts\/([^)]+\.woff2)\)/',
                static fn (array $m): string => 'url(data:font/woff2;base64,'.base64_encode((string) file_get_contents($base.'fonts/'.basename($m[1]))).')',
                $css,
            );
        }

        return self::$katexCss;
    }

    private static function katexScript(): string
    {
        return self::$katexScript ??= (string) file_get_contents(resource_path('documents/katex/katex.min.js'));
    }
}
