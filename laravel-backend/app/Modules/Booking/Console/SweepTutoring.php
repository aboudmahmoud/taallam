<?php

declare(strict_types=1);

namespace App\Modules\Booking\Console;

use App\Modules\Booking\Bookings\TutoringSweeps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Seat holds, waitlists and finished sessions of every tenant (Kotlin `TutoringSweeper`, every minute). */
#[Description('Expires unpaid tutoring holds, promotes waitlists and closes finished sessions')]
#[Signature('tutoring:sweep')]
final class SweepTutoring extends Command
{
    public function handle(TutoringSweeps $sweeps): int
    {
        $this->info('Changed '.$sweeps->sweep().' bookings');

        return self::SUCCESS;
    }
}
