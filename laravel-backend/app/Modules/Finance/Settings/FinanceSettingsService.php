<?php

declare(strict_types=1);

namespace App\Modules\Finance\Settings;

use App\Modules\Finance\Billing\Billing;
use App\Modules\Finance\Models\FinanceSetting;
use App\Modules\Finance\Support\FinanceCalendar;
use App\Platform\Audit\AuditTrail;
use App\Platform\Http\Problems\DomainProblem;
use App\Platform\Tenancy\TenantDB;

/** Late fee, grace days, reminder lead and receipt footer of the tenant (Kotlin `FinanceSettingsService`). */
final readonly class FinanceSettingsService
{
    public function __construct(private FinanceCalendar $calendar, private AuditTrail $audit) {}

    public function current(): ?FinanceSetting
    {
        return FinanceSetting::query()->oldest()->first();
    }

    /** @return array<string, mixed> */
    public function get(): array
    {
        return $this->dto($this->current());
    }

    /**
     * @param  array{amountMinor: int, currency: string}  $lateFee
     * @return array<string, mixed>
     */
    public function put(array $lateFee, int $graceDays, int $reminderDaysBefore, ?string $receiptFooter): array
    {
        if ($lateFee['amountMinor'] < 0 || $graceDays < 0 || $graceDays > 365 || $reminderDaysBefore < 0 || $reminderDaysBefore > 60) {
            throw new DomainProblem('invalid-settings', 'Values are out of range');
        }
        $currency = $this->calendar->currency();
        if ($lateFee['currency'] !== $currency) {
            throw new DomainProblem('currency-mismatch', "The late fee must be in {$currency}");
        }

        return TenantDB::transaction(function () use ($lateFee, $graceDays, $reminderDaysBefore, $receiptFooter): array {
            $s = FinanceSetting::query()->lockForUpdate()->oldest()->first() ?? new FinanceSetting;
            $s->late_fee_minor = $lateFee['amountMinor'];
            $s->late_fee_grace_days = $graceDays;
            $s->reminder_days_before = $reminderDaysBefore;
            $s->receipt_footer = $receiptFooter === null ? null : mb_substr(trim($receiptFooter), 0, 200);
            $s->save();
            $this->audit->record('finance.settings.update', 'FinanceSetting', $s->id, after: ['lateFee' => $s->late_fee_minor, 'grace' => $s->late_fee_grace_days]);

            return $this->dto($s);
        });
    }

    /** @return array<string, mixed> */
    private function dto(?FinanceSetting $s): array
    {
        return [
            'lateFee' => Billing::money($s->late_fee_minor ?? 0, $this->calendar->currency()), 'lateFeeGraceDays' => $s->late_fee_grace_days ?? 7,
            'reminderDaysBefore' => $s->reminder_days_before ?? 3, 'receiptFooter' => $s?->receipt_footer,
        ];
    }
}
