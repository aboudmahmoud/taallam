<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Modules\Analytics\Console\EvaluateEarlyWarnings;
use App\Modules\Analytics\Projections\AnalyticsProjection;
use App\Platform\Outbox\OutboxConsumers;
use Illuminate\Support\ServiceProvider;

/** Event-fed read models, analytics, dashboards, observations and surveys (Kotlin module `analytics`, M27–M30). */
final class AnalyticsServiceProvider extends ServiceProvider
{
    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(AnalyticsProjection::class);
        if ($this->app->runningInConsole()) {
            $this->commands([EvaluateEarlyWarnings::class]);
        }
    }
}
