<?php

declare(strict_types=1);

namespace App\Modules\Documents\Engine;

use App\Platform\Http\Problems\DomainProblem;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * A local Chrome/Chromium binary in headless mode (development machines and CI without containers). Each print gets
 * a throw-away profile; every host name resolves to nothing, so a page cannot reach the network.
 */
final readonly class ChromiumCliEngine implements PdfEngine
{
    public function __construct(private string $binary, private int $timeoutSeconds = 90) {}

    public function print(string $html): string
    {
        return $this->run($html, 'out.pdf', static fn (string $out): array => ['--no-pdf-header-footer', '--print-to-pdf='.$out]);
    }

    public function screenshot(string $html, int $widthPx, int $heightPx): string
    {
        return $this->run($html, 'out.png', static fn (string $out): array => ['--hide-scrollbars', "--window-size={$widthPx},{$heightPx}", '--screenshot='.$out]);
    }

    /** Chromium cannot merge: the pages are joined in PHP ({@see PdfMerger}). */
    public function merge(array $pdfs): string
    {
        return PdfMerger::merge($pdfs);
    }

    /** @param callable(string): list<string> $output */
    private function run(string $html, string $file, callable $output): string
    {
        $dir = sys_get_temp_dir().'/taallam-pdf-'.Str::random(16);
        File::ensureDirectoryExists($dir);
        try {
            File::put($dir.'/index.html', $html);
            $out = $dir.'/'.$file;
            $result = Process::timeout($this->timeoutSeconds)->run([
                $this->binary, '--headless', '--disable-gpu', '--no-sandbox', '--no-first-run', '--no-default-browser-check', '--disable-extensions',
                '--user-data-dir='.$dir.'/profile', '--host-resolver-rules=MAP * ~NOTFOUND', '--run-all-compositor-stages-before-draw',
                '--virtual-time-budget=15000', ...$output($out), 'file://'.$dir.'/index.html',
            ]);
            if (! is_file($out) || filesize($out) === 0) {
                Log::error("{$this->binary} ended with {$result->exitCode()} and no file: ".Str::substr($result->output().$result->errorOutput(), -2000));

                throw new DomainProblem('renderer-failed', 'The PDF renderer produced no file');
            }

            return (string) file_get_contents($out);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
