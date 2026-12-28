<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A currency rate valid from a day (Kotlin `ExchangeRate`).
 *
 * @property string $id
 * @property string $base
 * @property string $quote
 * @property string $rate
 * @property CarbonImmutable $valid_from
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_exchange_rate')]
#[UseFactory(ExchangeRateFactory::class)]
final class ExchangeRate extends Model
{
    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date',
            'version' => 'integer',
        ];
    }
}
