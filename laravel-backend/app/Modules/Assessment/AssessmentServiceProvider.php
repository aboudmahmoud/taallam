<?php

declare(strict_types=1);

namespace App\Modules\Assessment;

use App\Modules\Assessment\Questions\QuestionImportHandler;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Platform\Imports\ImportHandler;
use Illuminate\Support\ServiceProvider;

/** Question bank, exams and online attempts (Kotlin module `assessment`, R11–R15). */
final class AssessmentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per request: it caches the teacher's subjects of the day.
        $this->app->scoped(AssessmentAccess::class);
        $this->app->tag([QuestionImportHandler::class], ImportHandler::TAG);
    }
}
