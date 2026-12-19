<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Modules\Finance\Api\ExternalPayers;
use App\Modules\Finance\Support\FinanceAccess;
use Illuminate\Support\ServiceProvider;

/** Wires the finance module: external payers other modules tag. */
final class FinanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->when(FinanceAccess::class)->needs('$externals')->giveTagged(ExternalPayers::TAG);
    }
}
