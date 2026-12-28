<?php

declare(strict_types=1);

namespace App\Modules\Addons\Canteen;

use App\Modules\Addons\Canteen\Console\SweepCanteen;
use App\Modules\Addons\Canteen\Consumers\CanteenPayments;
use App\Platform\Outbox\OutboxConsumers;
use Illuminate\Support\ServiceProvider;

/** Canteen add-on (Kotlin `addons` canteen, M34): prepaid wallets, top-ups and purchases by student card. */
final class CanteenServiceProvider extends ServiceProvider
{
    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(CanteenPayments::class);
        if ($this->app->runningInConsole()) {
            $this->commands([SweepCanteen::class]);
        }
    }
}
