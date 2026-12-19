<?php

declare(strict_types=1);

namespace App\Modules\Communication\Console;

use App\Modules\Communication\Moderation\ChatSweeps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Scheduled announcements whose time has come, in every tenant (Kotlin `AnnouncementScheduler`, every minute). */
#[Description('Sends the scheduled announcements that are due')]
#[Signature('announcements:send-due')]
final class SendDueAnnouncements extends Command
{
    public function handle(ChatSweeps $sweeps): int
    {
        $this->info('Sent '.$sweeps->announcements().' announcements');

        return self::SUCCESS;
    }
}
