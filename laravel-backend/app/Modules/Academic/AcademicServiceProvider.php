<?php

declare(strict_types=1);

namespace App\Modules\Academic;

use App\Modules\Academic\Imports\ClassImportHandler;
use App\Modules\Academic\Imports\SubjectImportHandler;
use App\Modules\Academic\Reading\AcademicSearch;
use App\Modules\Academic\Reading\ClassesDataset;
use App\Platform\Imports\ImportHandler;
use App\Platform\Reporting\Dataset;
use App\Platform\Search\SearchProvider;
use Illuminate\Support\ServiceProvider;

/** Registers the academic module's importers (classes, subjects). */
final class AcademicServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ClassesDataset::class], Dataset::TAG);
        $this->app->tag([AcademicSearch::class], SearchProvider::TAG);
        $this->app->tag([ClassImportHandler::class, SubjectImportHandler::class], ImportHandler::TAG);
    }
}
