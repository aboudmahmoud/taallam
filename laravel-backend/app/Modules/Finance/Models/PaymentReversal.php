<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\PaymentReversalFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A void or refund, requested by one person and approved by another (Kotlin `PaymentReversal`, R20.5).
 *
 * @property string $id
 * @property string $payment_id
 * @property string $kind
 * @property int $amount_minor
 * @property string $currency
 * @property string $reason
 * @property string $status
 * @property string $requested_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $decided_at
 * @property string|null $review_comment
 * @property string|null $shift_id
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_payment_reversal')]
#[UseFactory(PaymentReversalFactory::class)]
final class PaymentReversal extends Model
{
    /** @use HasFactory<PaymentReversalFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'decided_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
