<?php

declare(strict_types=1);

namespace App\Modules\Reporting;

use App\Modules\Reporting\Engine\ReportEngine;
use App\Platform\Reporting\Dataset;
use App\Platform\Search\SearchProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Global search, general export and the report builder (Kotlin module `reporting`, M35). The modules that own the
 * records tag their datasets ({@see Dataset::TAG}) and search providers
 * ({@see SearchProvider::TAG}) in their own providers.
 */
final class ReportingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Per request: it keeps the tagged datasets once resolved.
        $this->app->scoped(ReportEngine::class);
    }
}
