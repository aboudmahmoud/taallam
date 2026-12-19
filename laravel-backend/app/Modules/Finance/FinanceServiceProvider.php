<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Modules\Finance\Api\ExternalPayers;
use App\Modules\Finance\Api\StaffLeave;
use App\Modules\Finance\BackOffice\BackOfficeService;
use App\Modules\Finance\Console\RunFinanceDaily;
use App\Modules\Finance\Consumers\ReceiptNotifier;
use App\Modules\Finance\Fees\FinanceSeeder;
use App\Modules\Finance\Gateways\PaymentGateway;
use App\Modules\Finance\Gateways\PaymentGateways;
use App\Modules\Finance\Reading\FinanceSearch;
use App\Modules\Finance\Reading\InvoicesDataset;
use App\Modules\Finance\Reading\PaymentsDataset;
use App\Modules\Finance\Support\FinanceAccess;
use App\Modules\Tenancy\Api\InstitutionSeeder;
use App\Platform\Outbox\OutboxConsumers;
use App\Platform\Reporting\Dataset;
use App\Platform\Search\SearchProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the finance module: external payers and staff leave other modules tag, the payment gateways (configured ones
 * plus any tagged {@see PaymentGateway::TAG}), the receipt notifier and the daily run command.
 */
final class FinanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([FinanceSeeder::class], InstitutionSeeder::TAG);
        $this->app->tag([InvoicesDataset::class, PaymentsDataset::class], Dataset::TAG);
        $this->app->tag([FinanceSearch::class], SearchProvider::TAG);
        $this->app->when(FinanceAccess::class)->needs('$externals')->giveTagged(ExternalPayers::TAG);
        $this->app->when(BackOfficeService::class)->needs('$leave')->giveTagged(StaffLeave::TAG);
        $this->app->bind(PaymentGateways::class, fn (): PaymentGateways => PaymentGateways::fromConfig($this->app->tagged(PaymentGateway::TAG)));
    }

    public function boot(OutboxConsumers $consumers): void
    {
        $consumers->register(ReceiptNotifier::class);
        if ($this->app->runningInConsole()) {
            $this->commands([RunFinanceDaily::class]);
        }
    }
}
