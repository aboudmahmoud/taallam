<?php

declare(strict_types=1);

namespace App\Modules\Support;

use App\Modules\Files\Api\FileAccessResolver;
use App\Modules\Support\Console\SweepSupport;
use App\Modules\Support\Privacy\PrivacyFileAccess;
use Illuminate\Support\ServiceProvider;

/** Tickets, lesson Q&A, improvement plans and data-subject requests (Kotlin module `support`, M10). */
final class SupportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PrivacyFileAccess::class], FileAccessResolver::TAG);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SweepSupport::class]);
        }
    }
}
