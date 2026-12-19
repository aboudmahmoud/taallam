<?php

declare(strict_types=1);

namespace App\Modules\Communication\Console;

use App\Modules\Communication\Moderation\ChatSweeps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Chat retention of every tenant (Kotlin `ChatRetention.sweep`, every 6 hours). */
#[Description('Deletes chat messages older than each school\'s retention, except reported ones')]
#[Signature('chat:retention')]
final class PurgeChatMessages extends Command
{
    public function handle(ChatSweeps $sweeps): int
    {
        $this->info('Deleted '.$sweeps->retention().' messages');

        return self::SUCCESS;
    }
}
