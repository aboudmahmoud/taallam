<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Console;

use App\Modules\Analytics\Warnings\EarlyWarnings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** The daily early-warning pass of every tenant (Kotlin `EarlyWarnings.daily`, 05:30). */
#[Description('Evaluates the early-warning rules for every student of every tenant')]
#[Signature('analytics:early-warnings')]
final class EvaluateEarlyWarnings extends Command
{
    public function handle(EarlyWarnings $warnings): int
    {
        $this->info('Evaluated '.$warnings->daily().' tenants');

        return self::SUCCESS;
    }
}
