<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\ReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The receipt of a posted payment, numbered gap-free per branch and year (Kotlin `Receipt`).
 *
 * @property string $id
 * @property string $payment_id
 * @property string $branch_id
 * @property int $year
 * @property int|null $seq
 * @property string $number
 * @property bool $offline
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_receipt')]
#[UseFactory(ReceiptFactory::class)]
final class Receipt extends Model
{
    /** @use HasFactory<ReceiptFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'seq' => 'integer',
            'offline' => 'boolean',
            'version' => 'integer',
        ];
    }
}
