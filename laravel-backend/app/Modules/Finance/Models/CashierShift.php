<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\CashierShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A cashier's drawer from opening float to count (Kotlin `CashierShift`, R20.4).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $cashier_id
 * @property CarbonImmutable $opened_at
 * @property int $opening_float_minor
 * @property string $currency
 * @property CarbonImmutable|null $closed_at
 * @property array<mixed>|null $counted_denominations
 * @property int|null $counted_minor
 * @property int|null $expected_minor
 * @property int|null $variance_minor
 * @property string|null $note
 * @property string $status
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_cashier_shift')]
#[UseFactory(CashierShiftFactory::class)]
final class CashierShift extends Model
{
    /** @use HasFactory<CashierShiftFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'opened_at' => 'immutable_datetime',
            'opening_float_minor' => 'integer',
            'closed_at' => 'immutable_datetime',
            'counted_denominations' => 'array',
            'counted_minor' => 'integer',
            'expected_minor' => 'integer',
            'variance_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
