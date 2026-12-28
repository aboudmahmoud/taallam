<?php

declare(strict_types=1);

namespace App\Modules\Booking;

use App\Modules\Booking\Console\SweepTutoring;
use App\Modules\Booking\Consumers\TutoringPayments;
use App\Modules\Booking\Support\ExternalLearnerPayers;
use App\Modules\Finance\Api\ExternalPayers;
use App\Platform\Outbox\OutboxConsumers;
use Illuminate\Support\ServiceProvider;

/** Tutoring: offerings, external learners, bookings, waitlists, check-in and settlements (Kotlin module `booking`, M26). */
final class BookingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ExternalLearnerPayers::class], ExternalPayers::TAG);
    }

    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(TutoringPayments::class);
        if ($this->app->runningInConsole()) {
            $this->commands([SweepTutoring::class]);
        }
    }
}
