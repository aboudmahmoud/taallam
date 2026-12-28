<?php

declare(strict_types=1);

namespace App\Modules\Addons\LiveClass;

use App\Modules\Addons\LiveClass\Meetings\MeetingProvider;
use App\Modules\Addons\LiveClass\Meetings\MeetingProviders;
use Illuminate\Support\ServiceProvider;

/** Live classes add-on (Kotlin `addons` live classes, M34): Jitsi and Zoom, each offered once its settings are configured. */
final class LiveClassServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(function (): MeetingProviders {
            /** @var iterable<MeetingProvider> $extra */
            $extra = $this->app->tagged(MeetingProviders::TAG);

            return MeetingProviders::fromConfig($extra);
        });
    }
}
