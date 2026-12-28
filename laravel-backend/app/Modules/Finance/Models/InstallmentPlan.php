<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\InstallmentPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * How a structure is paid over the year (Kotlin `InstallmentPlan`).
 *
 * @property string $id
 * @property string $structure_id
 * @property array<mixed> $name
 * @property bool $is_default
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_installment_plan')]
#[UseFactory(InstallmentPlanFactory::class)]
final class InstallmentPlan extends Model
{
    /** @use HasFactory<InstallmentPlanFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'is_default' => 'boolean',
            'version' => 'integer',
        ];
    }
}
