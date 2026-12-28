<?php

declare(strict_types=1);

namespace App\Modules\Documents\Engine;

use App\Platform\Http\Problems\DomainProblem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;

/**
 * Gotenberg 8 (`POST /forms/chromium/convert/html`, the page as `index.html`). The page sets its own size and margins
 * with CSS (`preferCssPageSize`) and flags `window.status = 'ready'` once equations are typeset.
 */
final readonly class GotenbergEngine implements PdfEngine
{
    public function __construct(private Factory $http, private string $baseUrl, private int $timeoutSeconds = 90) {}

    public function print(string $html): string
    {
        return $this->send('/forms/chromium/convert/html', $html, ['preferCssPageSize' => 'true', 'printBackground' => 'true']);
    }

    public function screenshot(string $html, int $widthPx, int $heightPx): string
    {
        return $this->send('/forms/chromium/screenshot/html', $html, ['width' => (string) $widthPx, 'height' => (string) $heightPx, 'clip' => 'true', 'format' => 'png']);
    }

    /** Gotenberg's `/forms/pdfengines/merge`: files are merged in the alphabetical order of their names. */
    public function merge(array $pdfs): string
    {
        if (count($pdfs) === 1) {
            return $pdfs[0];
        }
        $request = $this->http->connectTimeout(10)->timeout($this->timeoutSeconds)->asMultipart();
        foreach ($pdfs as $i => $pdf) {
            $request = $request->attach('files', $pdf, sprintf('%06d.pdf', $i + 1), ['Content-Type' => 'application/pdf']);
        }
        try {
            $response = $request->post(rtrim($this->baseUrl, '/').'/forms/pdfengines/merge');
        } catch (ConnectionException) {
            throw new DomainProblem('renderer-failed', 'The PDF renderer could not be reached');
        }
        if ($response->status() !== 200) {
            throw new DomainProblem('renderer-failed', 'The PDF renderer answered '.$response->status());
        }

        return $response->body();
    }

    /** @param array<string, string> $fields */
    private function send(string $route, string $html, array $fields): string
    {
        $request = $this->http->connectTimeout(10)->timeout($this->timeoutSeconds)->asMultipart();
        foreach ([...$fields, 'waitForExpression' => "window.status === 'ready'"] as $name => $value) {
            $request = $request->attach($name, $value);
        }
        /** @var PendingRequest $request */
        $request = $request->attach('files', $html, 'index.html', ['Content-Type' => 'text/html; charset=utf-8']);
        try {
            $response = $request->post(rtrim($this->baseUrl, '/').$route);
        } catch (ConnectionException) {
            throw new DomainProblem('renderer-failed', 'The PDF renderer could not be reached');
        }
        if ($response->status() !== 200) {
            throw new DomainProblem('renderer-failed', 'The PDF renderer answered '.$response->status());
        }

        return $response->body();
    }
}
