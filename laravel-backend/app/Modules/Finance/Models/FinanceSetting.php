<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\FinanceSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenant finance settings: late fee, grace days, reminders, receipt footer (Kotlin `FinanceSetting`).
 *
 * @property string $id
 * @property int $late_fee_minor
 * @property int $late_fee_grace_days
 * @property int $reminder_days_before
 * @property string|null $receipt_footer
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_setting')]
#[UseFactory(FinanceSettingFactory::class)]
final class FinanceSetting extends Model
{
    /** @use HasFactory<FinanceSettingFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'late_fee_minor' => 'integer',
            'late_fee_grace_days' => 'integer',
            'reminder_days_before' => 'integer',
            'version' => 'integer',
        ];
    }
}
