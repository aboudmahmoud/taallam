<?php

declare(strict_types=1);

namespace App\Modules\Finance\Console;

use App\Modules\Finance\Jobs\FinanceJobs;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** The daily finance run of every tenant (Kotlin `FinanceJobs.runAll`, cron `taallam.finance.daily_cron`). */
#[Description('Overdue invoices, late fees, due reminders and stale online checkouts of every tenant')]
#[Signature('finance:daily')]
final class RunFinanceDaily extends Command
{
    public function handle(FinanceJobs $jobs): int
    {
        $jobs->runAll();

        return self::SUCCESS;
    }
}
