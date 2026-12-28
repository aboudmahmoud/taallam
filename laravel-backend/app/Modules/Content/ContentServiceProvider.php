<?php

declare(strict_types=1);

namespace App\Modules\Content;

use App\Modules\Content\Consumers\ContentPublishedNotifier;
use App\Modules\Content\Consumers\HomeworkAssignedNotifier;
use App\Modules\Content\Consumers\HomeworkGradedNotifier;
use App\Modules\Content\Library\ContentFileAccess;
use App\Modules\Content\Reading\ContentSearch;
use App\Modules\Content\Reading\HomeworkDataset;
use App\Modules\Files\Api\FileAccessResolver;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Reporting\Dataset;
use App\Platform\Search\SearchProvider;
use Illuminate\Support\ServiceProvider;

/** The teaching library and homework (Kotlin module `content`, R6–R7). */
final class ContentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([HomeworkDataset::class], Dataset::TAG);
        $this->app->tag([ContentSearch::class], SearchProvider::TAG);
        $this->app->tag([ContentFileAccess::class], FileAccessResolver::TAG);
    }

    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(HomeworkAssignedNotifier::class);
        $consumers->register(HomeworkGradedNotifier::class);
        $consumers->register(ContentPublishedNotifier::class);
    }
}
