<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\FeeStructureLineFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One fee item of a structure (Kotlin `FeeStructureLine`).
 *
 * @property string $id
 * @property string $structure_id
 * @property string $fee_item_id
 * @property int $amount_minor
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_fee_structure_line')]
#[UseFactory(FeeStructureLineFactory::class)]
final class FeeStructureLine extends Model
{
    /** @use HasFactory<FeeStructureLineFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
