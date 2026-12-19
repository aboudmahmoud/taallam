<?php

declare(strict_types=1);

namespace App\Modules\Grading;

use App\Modules\Files\Api\FileAccessResolver;
use App\Modules\Grading\Cards\ReportCardFileAccess;
use App\Modules\Grading\Consumers\AppealPayments;
use App\Modules\Grading\Consumers\OnlineMarks;
use App\Modules\Grading\Consumers\ReportCardReissuer;
use App\Modules\Grading\Consumers\ResultsPublishedNotifier;
use App\Modules\Grading\Marks\MarksImportHandler;
use App\Modules\Grading\Results\GradingSeeder;
use App\Modules\Grading\Results\ResultsDataset;
use App\Modules\Grading\Support\GradingAccess;
use App\Modules\Tenancy\Api\InstitutionSeeder;
use App\Platform\Imports\ImportHandler;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Reporting\Dataset;
use Illuminate\Support\ServiceProvider;

/** Marks, schemes, results, report cards and appeals (Kotlin module `grading`, R15–R18). */
final class GradingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([GradingSeeder::class], InstitutionSeeder::TAG);
        $this->app->tag([ResultsDataset::class], Dataset::TAG);
        $this->app->scoped(GradingAccess::class);
        $this->app->tag([MarksImportHandler::class], ImportHandler::TAG);
        $this->app->tag([ReportCardFileAccess::class], FileAccessResolver::TAG);
    }

    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(OnlineMarks::class);
        $consumers->register(ResultsPublishedNotifier::class);
        $consumers->register(ReportCardReissuer::class);
        $consumers->register(AppealPayments::class);
    }
}
