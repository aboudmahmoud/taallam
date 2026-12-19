<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\PaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Money received from or for a student (Kotlin `Payment`, R20.1).
 *
 * @property string $id
 * @property string $student_id
 * @property string|null $payer_guardian_id
 * @property string $branch_id
 * @property string|null $shift_id
 * @property string|null $cashier_id
 * @property string $method
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $reference
 * @property string|null $gateway
 * @property string|null $gateway_txn_id
 * @property string|null $idempotency_key
 * @property string $status
 * @property CarbonImmutable|null $posted_at
 * @property CarbonImmutable $collected_at
 * @property int $refunded_minor
 * @property CarbonImmutable|null $checkout_expires_at
 * @property string|null $checkout_url
 * @property array<mixed> $invoice_ids
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_payment')]
#[UseFactory(PaymentFactory::class)]
final class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'posted_at' => 'immutable_datetime',
            'collected_at' => 'immutable_datetime',
            'refunded_minor' => 'integer',
            'checkout_expires_at' => 'immutable_datetime',
            'invoice_ids' => 'array',
            'version' => 'integer',
        ];
    }
}
