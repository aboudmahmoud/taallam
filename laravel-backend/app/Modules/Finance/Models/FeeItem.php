<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\FeeItemFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A fee in the catalogue (Kotlin `FeeItem`, R19.1).
 *
 * @property string $id
 * @property string $code
 * @property array<mixed> $name
 * @property string $kind
 * @property bool $optional
 * @property bool $taxable
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_fee_item')]
#[UseFactory(FeeItemFactory::class)]
final class FeeItem extends Model
{
    /** @use HasFactory<FeeItemFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'optional' => 'boolean',
            'taxable' => 'boolean',
            'version' => 'integer',
        ];
    }
}
