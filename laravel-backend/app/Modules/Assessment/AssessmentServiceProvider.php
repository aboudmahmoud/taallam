<?php

declare(strict_types=1);

namespace App\Modules\Assessment;

use App\Modules\Assessment\Console\AutoSubmitAttempts;
use App\Modules\Assessment\Questions\QuestionImportHandler;
use App\Modules\Assessment\Questions\QuestionSearch;
use App\Modules\Assessment\Support\AssessmentAccess;
use App\Platform\Imports\ImportHandler;
use App\Platform\Search\SearchProvider;
use Illuminate\Support\ServiceProvider;

/** Question bank, exams and online attempts (Kotlin module `assessment`, R11–R15). */
final class AssessmentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([QuestionSearch::class], SearchProvider::TAG);
        // One per request: it caches the teacher's subjects of the day.
        $this->app->scoped(AssessmentAccess::class);
        $this->app->tag([QuestionImportHandler::class], ImportHandler::TAG);
    }

    public function boot(): void
    {
        // Scheduled in routes/console.php: the scheduler runs it as `artisan …`, so it must be registered.
        if ($this->app->runningInConsole()) {
            $this->commands([AutoSubmitAttempts::class]);
        }
    }
}
