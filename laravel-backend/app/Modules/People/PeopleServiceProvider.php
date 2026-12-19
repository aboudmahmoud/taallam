<?php

declare(strict_types=1);

namespace App\Modules\People;

use App\Modules\Academic\Api\EnrollmentCounter;
use App\Modules\Academic\Api\RolloverRunner;
use App\Modules\Files\Api\FileAccessResolver;
use App\Modules\Identity\Api\ScopeDataProvider;
use App\Modules\People\Imports\GuardianImportHandler;
use App\Modules\People\Imports\StaffImportHandler;
use App\Modules\People\Imports\StudentImportHandler;
use App\Modules\People\Integration\EnrollmentCounts;
use App\Modules\People\Integration\PeopleScopeData;
use App\Modules\People\Integration\StudentFileAccess;
use App\Modules\People\Reading\PeopleSearch;
use App\Modules\People\Reading\StaffDataset;
use App\Modules\People\Reading\StudentsDataset;
use App\Modules\People\Rollover\RolloverService;
use App\Modules\People\Usage\PeopleUsage;
use App\Modules\Tenancy\Api\UsageMeter;
use App\Platform\Imports\ImportHandler;
use App\Platform\Reporting\Dataset;
use App\Platform\Search\SearchProvider;
use Illuminate\Support\ServiceProvider;

/** Wires the people module's implementations of other modules' ports. */
final class PeopleServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PeopleUsage::class], UsageMeter::TAG);
        $this->app->tag([StudentsDataset::class, StaffDataset::class], Dataset::TAG);
        $this->app->tag([PeopleSearch::class], SearchProvider::TAG);
        $this->app->singleton(ScopeDataProvider::class, PeopleScopeData::class);
        $this->app->singleton(EnrollmentCounter::class, EnrollmentCounts::class);
        $this->app->singleton(RolloverRunner::class, RolloverService::class);
        $this->app->singleton(StudentFileAccess::class);
        $this->app->tag([StudentFileAccess::class], FileAccessResolver::TAG);
        $this->app->tag([StudentImportHandler::class, GuardianImportHandler::class, StaffImportHandler::class], ImportHandler::TAG);
    }
}
