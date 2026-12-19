<?php

declare(strict_types=1);

namespace App\Modules\Support\Console;

use App\Modules\Support\Tickets\SupportSweeps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Overdue tickets and plan reviews of every tenant (Kotlin `SupportSweeps`, every 10 minutes). */
#[Description('Announces overdue tickets and improvement plans due for review')]
#[Signature('support:sweep')]
final class SweepSupport extends Command
{
    public function handle(SupportSweeps $sweeps): int
    {
        $this->info('Announced '.$sweeps->sweep().' tickets and plans');

        return self::SUCCESS;
    }
}
