<?php

declare(strict_types=1);

namespace App\Modules\Academic;

use App\Modules\Academic\Imports\ClassImportHandler;
use App\Modules\Academic\Imports\SubjectImportHandler;
use App\Platform\Imports\ImportHandler;
use Illuminate\Support\ServiceProvider;

/** Registers the academic module's importers (classes, subjects). */
final class AcademicServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ClassImportHandler::class, SubjectImportHandler::class], ImportHandler::TAG);
    }
}
