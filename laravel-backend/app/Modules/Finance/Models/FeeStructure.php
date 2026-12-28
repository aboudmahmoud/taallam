<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\FeeStructureFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Fees of a grade for a year, with installment plans (Kotlin `FeeStructure`).
 *
 * @property string $id
 * @property string $branch_id
 * @property string $academic_year_id
 * @property string $grade_node_id
 * @property array<mixed> $name
 * @property string $currency
 * @property string $status
 * @property int $total_minor
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_fee_structure')]
#[UseFactory(FeeStructureFactory::class)]
final class FeeStructure extends Model
{
    /** @use HasFactory<FeeStructureFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'total_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
