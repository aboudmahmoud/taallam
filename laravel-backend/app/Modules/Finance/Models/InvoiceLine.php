<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\InvoiceLineFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One fee of an invoice with its discount (Kotlin `InvoiceLine`).
 *
 * @property string $id
 * @property string $invoice_id
 * @property string $fee_item_id
 * @property array<mixed> $description
 * @property int $amount_minor
 * @property int $discount_minor
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_invoice_line')]
#[UseFactory(InvoiceLineFactory::class)]
final class InvoiceLine extends Model
{
    /** @use HasFactory<InvoiceLineFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'description' => 'array',
            'amount_minor' => 'integer',
            'discount_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
