<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\PayrollRunFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A month's payroll, prepared, approved and posted (Kotlin `PayrollRun`, R22.3).
 *
 * @property string $id
 * @property string|null $branch_id
 * @property string $period
 * @property string $status
 * @property int $total_minor
 * @property string $currency
 * @property string|null $prepared_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $posted_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_payroll_run')]
#[UseFactory(PayrollRunFactory::class)]
final class PayrollRun extends Model
{
    /** @use HasFactory<PayrollRunFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'total_minor' => 'integer',
            'posted_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
