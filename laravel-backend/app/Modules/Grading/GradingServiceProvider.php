<?php

declare(strict_types=1);

namespace App\Modules\Grading;

use App\Modules\Grading\Consumers\OnlineMarks;
use App\Modules\Grading\Consumers\ResultsPublishedNotifier;
use App\Modules\Grading\Marks\MarksImportHandler;
use App\Modules\Grading\Support\GradingAccess;
use App\Platform\Imports\ImportHandler;
use App\Platform\Outbox\OutboxConsumers;
use Illuminate\Support\ServiceProvider;

/** Marks, schemes, results, report cards and appeals (Kotlin module `grading`, R15–R18). */
final class GradingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(GradingAccess::class);
        $this->app->tag([MarksImportHandler::class], ImportHandler::TAG);
    }

    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(OnlineMarks::class);
        $consumers->register(ResultsPublishedNotifier::class);
    }
}
