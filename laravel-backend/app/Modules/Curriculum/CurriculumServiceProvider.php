<?php

declare(strict_types=1);

namespace App\Modules\Curriculum;

use App\Modules\Curriculum\Assignments\AssignmentService;
use App\Modules\Curriculum\Imports\SyllabusImportHandler;
use App\Modules\Curriculum\Sync\MarkTaughtSyncOp;
use App\Modules\People\Api\TeachingScopeProvider;
use App\Platform\Imports\ImportHandler;
use App\Platform\Sync\SyncOpHandler;
use Illuminate\Support\ServiceProvider;

/** Wires the curriculum module's implementations of other modules' ports. */
final class CurriculumServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TeachingScopeProvider::class, AssignmentService::class);
        $this->app->tag([SyllabusImportHandler::class], ImportHandler::TAG);
        $this->app->tag([MarkTaughtSyncOp::class], SyncOpHandler::TAG);
    }
}
