<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A student's invoice (Kotlin `Invoice`, R19.2).
 *
 * @property string $id
 * @property string $student_id
 * @property string $branch_id
 * @property string $number
 * @property string|null $assignment_id
 * @property string|null $installment_id
 * @property CarbonImmutable $issued_on
 * @property CarbonImmutable $due_on
 * @property int $total_minor
 * @property int $discount_minor
 * @property int $paid_minor
 * @property string $currency
 * @property string $status
 * @property string $source
 * @property string|null $source_key
 * @property CarbonImmutable|null $overdue_notified_at
 * @property CarbonImmutable|null $reminded_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_invoice')]
#[UseFactory(InvoiceFactory::class)]
final class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'issued_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'total_minor' => 'integer',
            'discount_minor' => 'integer',
            'paid_minor' => 'integer',
            'overdue_notified_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
