<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Console;

use App\Modules\Backoffice\Plans\PlatformMetering;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Kotlin `PlatformMetering.nightly` (`taallam.platform.metering-cron`, Africa/Cairo): yesterday's usage, then the invoices due. */
#[Signature('platform:meter')]
#[Description('Measures every institution\'s usage of yesterday and issues the platform invoices of finished periods')]
final class MeterPlatform extends Command
{
    public function handle(PlatformMetering $metering): int
    {
        $metering->nightly();

        return self::SUCCESS;
    }
}
