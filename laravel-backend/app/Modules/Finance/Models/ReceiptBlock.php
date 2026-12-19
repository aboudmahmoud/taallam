<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Finance\ReceiptBlockFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Receipt numbers reserved for an offline device during a shift (Kotlin `ReceiptBlock`).
 *
 * @property string $id
 * @property string $shift_id
 * @property string $branch_id
 * @property string $device_id
 * @property string $prefix
 * @property int $from_no
 * @property int $to_no
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_receipt_block')]
#[UseFactory(ReceiptBlockFactory::class)]
final class ReceiptBlock extends Model
{
    /** @use HasFactory<ReceiptBlockFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'from_no' => 'integer',
            'to_no' => 'integer',
            'version' => 'integer',
        ];
    }
}
