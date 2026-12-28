<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\DiscountRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A discount kind with its value and conditions (Kotlin `DiscountRule`, R19.3).
 *
 * @property string $id
 * @property string $kind
 * @property array<mixed> $name
 * @property string $value_type
 * @property string $value
 * @property array<mixed> $conditions
 * @property array<mixed> $fee_item_ids
 * @property bool $requires_approval
 * @property string|null $currency
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_discount_rule')]
#[UseFactory(DiscountRuleFactory::class)]
final class DiscountRule extends Model
{
    /** @use HasFactory<DiscountRuleFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'conditions' => 'array',
            'fee_item_ids' => 'array',
            'requires_approval' => 'boolean',
            'version' => 'integer',
        ];
    }
}
