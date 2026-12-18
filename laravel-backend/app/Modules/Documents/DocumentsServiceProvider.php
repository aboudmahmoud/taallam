<?php

declare(strict_types=1);

namespace App\Modules\Documents;

use App\Modules\Documents\Engine\ChromiumCliEngine;
use App\Modules\Documents\Engine\GotenbergEngine;
use App\Modules\Documents\Engine\PdfEngine;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

/**
 * Chooses the PDF engine as Kotlin `DocumentsService`: Gotenberg when `taallam.documents.gotenberg_url` is set, else a
 * local Chromium at `taallam.documents.chromium_path`, else none (printing answers `renderer-unavailable`).
 */
final class DocumentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DocumentsApi::class);
        $gotenberg = config('taallam.documents.gotenberg_url');
        $chromium = config('taallam.documents.chromium_path');
        if (is_string($gotenberg) && trim($gotenberg) !== '') {
            $this->app->singleton(PdfEngine::class, fn (): PdfEngine => new GotenbergEngine($this->app->make(Factory::class), trim($gotenberg)));
        } elseif (is_string($chromium) && trim($chromium) !== '' && is_executable(trim($chromium))) {
            $this->app->singleton(PdfEngine::class, static fn (): PdfEngine => new ChromiumCliEngine(trim($chromium)));
        } elseif (! $this->app->runningUnitTests()) {
            Log::warning('No PDF renderer configured (taallam.documents.gotenberg_url or chromium_path); printing is unavailable');
        }
    }
}
