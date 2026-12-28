<?php

declare(strict_types=1);

namespace App\Modules\Imports;

use App\Modules\Imports\Engine\ImportEngine;
use App\Platform\Imports\ImportHandler;
use Illuminate\Support\ServiceProvider;

/** The import engine takes every handler that modules tag with ImportHandler::TAG. */
final class ImportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->when(ImportEngine::class)->needs('$handlers')->giveTagged(ImportHandler::TAG);
    }
}
