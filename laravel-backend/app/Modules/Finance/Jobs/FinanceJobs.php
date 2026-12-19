<?php

declare(strict_types=1);

namespace App\Modules\Finance\Jobs;

use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Billing\FeeKinds;
use App\Modules\Finance\Gateways\Signatures;
use App\Modules\Finance\Models\FeeItem;
use App\Modules\Finance\Models\FinanceSetting;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Finance\Payments\OnlinePayments;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Modules\Notification\Api\NotificationCategory;
use App\Modules\Notification\Api\NotificationRequest;
use App\Modules\Notification\NotificationApi;
use App\Modules\People\PeopleApi;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Cache\TenantLocks;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Daily finance work per tenant (Kotlin `FinanceJobs`, R19.6, R21.2): marks unpaid invoices OVERDUE and tells guardians
 * once, adds the late fee after the grace period (once per invoice, keyed `late:<invoice>`), reminds guardians before an
 * installment is due and fails abandoned online checkouts. Safe to run more than once a day and on several instances: a
 * lock per tenant (the database cache store's, where Kotlin takes an advisory lock) and idempotent keys.
 */
final readonly class FinanceJobs
{
    private const int LOCK_SECONDS = 900;

    public function __construct(
        private TenancyApi $tenancy,
        private SystemAccess $system,
        private Billing $billing,
        private OnlinePayments $online,
        private PeopleApi $people,
        private NotificationApi $notifications,
        private FinanceCalendar $calendar,
        private TenantLocks $locks,
    ) {}

    /** Every active tenant, each on its own; one failing does not stop the others. */
    public function runAll(): void
    {
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $this->system->asSystem($tenant, 'finance daily run', fn (): ?array => $this->runDaily($this->calendar->today()));
            } catch (Throwable $e) {
                Log::error("Finance daily run failed for tenant {$tenant}: ".$e->getMessage());
            }
        }
    }

    /**
     * Runs as the current tenant; null when another instance holds the tenant's lock.
     *
     * @return array{overdue: int, lateFees: int, reminders: int, expired: int}|null
     */
    public function runDaily(CarbonImmutable $today): ?array
    {
        $lock = $this->locks->lock('finance-daily', self::LOCK_SECONDS);
        if (! $lock->get()) {
            return null;
        }
        try {
            return TenantDB::transaction(fn (): array => $this->daily($today));
        } finally {
            $lock->release();
        }
    }

    /** @return array{overdue: int, lateFees: int, reminders: int, expired: int} */
    private function daily(CarbonImmutable $today): array
    {
        $setting = FinanceSetting::query()->oldest()->first();
        $fee = $setting === null ? 0 : $setting->late_fee_minor;
        $grace = $setting === null ? 7 : $setting->late_fee_grace_days;
        $overdue = 0;
        $lateFees = 0;
        $due = Invoice::query()->whereIn('status', Billing::UNPAID)->whereDate('due_on', '<', $today->toDateString())->oldest('due_on')->orderBy('id')->lockForUpdate()->get()->all();
        $guardians = $this->people->guardianUsers(array_values(array_unique(array_map(static fn (Invoice $i): string => $i->student_id, $due))));
        foreach ($due as $inv) {
            Billing::refreshStatus($inv, $today);
            if ($inv->overdue_notified_at === null && $inv->status === 'OVERDUE') {
                $this->notify($guardians[$inv->student_id] ?? [], 'finance.invoice-overdue', $inv, "overdue:{$inv->id}");
                $inv->overdue_notified_at = $this->calendar->now();
                $overdue++;
            }
            $inv->save();
            if ($fee > 0 && $inv->source !== 'LATE_FEE' && $inv->status === 'OVERDUE' && $inv->due_on->addDays($grace)->lt($today)
                && ! Invoice::query()->where('source_key', "late:{$inv->id}")->exists()) {
                $item = FeeItem::query()->where('kind', 'LATE_FEE')->oldest()->orderBy('id')->first() ?? FeeItem::query()->create([
                    'code' => 'SYS-LATE_FEE', 'name' => ['ar' => FeeKinds::ARABIC['LATE_FEE'], 'en' => 'Late fee'], 'kind' => 'LATE_FEE', 'optional' => true, 'taxable' => false,
                ]);
                $this->billing->createInvoice(
                    $inv->student_id, $inv->branch_id, $today->addDays(7),
                    [['feeItemId' => $item->id, 'description' => ['ar' => "غرامة تأخير {$inv->number}", 'en' => "Late fee {$inv->number}"], 'amountMinor' => $fee]],
                    $inv->currency, 'LATE_FEE', "late:{$inv->id}", $today,
                );
                $lateFees++;
            }
        }
        $remindOn = $today->addDays($setting === null ? 3 : $setting->reminder_days_before);
        $upcoming = Invoice::query()->whereIn('status', Billing::UNPAID)->whereDate('due_on', $remindOn->toDateString())->whereNull('reminded_at')->orderBy('id')->lockForUpdate()->get()->all();
        $upcomingGuardians = $this->people->guardianUsers(array_values(array_unique(array_map(static fn (Invoice $i): string => $i->student_id, $upcoming))));
        foreach ($upcoming as $inv) {
            $this->notify($upcomingGuardians[$inv->student_id] ?? [], 'finance.installment-due', $inv, "due:{$inv->id}");
            $inv->reminded_at = $this->calendar->now();
            $inv->save();
        }

        return ['overdue' => $overdue, 'lateFees' => $lateFees, 'reminders' => count($upcoming), 'expired' => $this->online->expireStale($this->calendar->now())];
    }

    /** @param list<string> $users */
    private function notify(array $users, string $eventKey, Invoice $inv, string $dedup): void
    {
        if ($users === []) {
            return;
        }
        $this->notifications->notify(new NotificationRequest(
            $users, $eventKey, NotificationCategory::Finance,
            ['invoiceNumber' => $inv->number, 'amount' => Signatures::major(Billing::balance($inv)), 'currency' => $inv->currency, 'dueOn' => $inv->due_on->toDateString()],
            $dedup, "taallam://students/{$inv->student_id}/fees",
        ));
    }
}
