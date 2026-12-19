<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\PaymentAllocationFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The part of a payment that went to one invoice (Kotlin `PaymentAllocation`).
 *
 * @property string $id
 * @property string $payment_id
 * @property string $invoice_id
 * @property int $amount_minor
 * @property int $reversed_minor
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_payment_allocation')]
#[UseFactory(PaymentAllocationFactory::class)]
final class PaymentAllocation extends Model
{
    /** @use HasFactory<PaymentAllocationFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'reversed_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
