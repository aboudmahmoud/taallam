<?php

declare(strict_types=1);

namespace App\Modules\Scheduling;

use App\Modules\Scheduling\Sync\TimetableSync;
use App\Platform\Sync\SyncCollection;
use Illuminate\Support\ServiceProvider;

/** Wires the scheduling module's offline collection. */
final class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([TimetableSync::class], SyncCollection::TAG);
    }
}
