<?php

declare(strict_types=1);

namespace App\Modules\Addons\Canteen\Console;

use App\Modules\Addons\Canteen\CanteenSweeps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Unpaid canteen top-ups of every tenant (Kotlin `CanteenSweeper`, hourly). */
#[Description('Cancels canteen top-ups nobody paid for three days')]
#[Signature('canteen:sweep')]
final class SweepCanteen extends Command
{
    public function handle(CanteenSweeps $sweeps): int
    {
        $this->info('Cancelled '.$sweeps->sweep().' top-ups');

        return self::SUCCESS;
    }
}
