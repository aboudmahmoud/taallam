<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\InstallmentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One due date and share of a plan (Kotlin `Installment`).
 *
 * @property string $id
 * @property string $plan_id
 * @property int $ordinal
 * @property CarbonImmutable $due_on
 * @property string $share_pct
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_installment')]
#[UseFactory(InstallmentFactory::class)]
final class Installment extends Model
{
    /** @use HasFactory<InstallmentFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'ordinal' => 'integer',
            'due_on' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
