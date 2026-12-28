<?php

declare(strict_types=1);

namespace App\Modules\Notification\Console;

use App\Modules\Notification\Delivery\DeliveryDispatcher;
use App\Platform\Time\Instant;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** `notifications:sweep`: retries and deferred (quiet-hours) deliveries of every tenant (scheduled every 30 seconds). */
#[Description('Send due push and SMS deliveries of every tenant')]
#[Signature('notifications:sweep')]
final class SweepNotifications extends Command
{
    public function handle(DeliveryDispatcher $dispatcher): int
    {
        $this->info('Attempted '.$dispatcher->sweep(Instant::now()).' deliveries');

        return self::SUCCESS;
    }
}
