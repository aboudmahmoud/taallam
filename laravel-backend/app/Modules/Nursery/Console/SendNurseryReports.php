<?php

declare(strict_types=1);

namespace App\Modules\Nursery\Console;

use App\Modules\Nursery\Reports\DailyReportSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Kotlin `DailyReportSender.sweep` (`taallam.nursery.sweep-interval-ms`, every five minutes). */
#[Signature('nursery:send-reports')]
#[Description('Sends the nurseries\' daily reports whose sending time has come')]
final class SendNurseryReports extends Command
{
    public function handle(DailyReportSender $sender): int
    {
        $sender->sweepAll();

        return self::SUCCESS;
    }
}
