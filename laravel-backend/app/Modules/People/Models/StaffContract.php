<?php

declare(strict_types=1);

namespace App\Modules\People\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\People\StaffContractFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Pay terms of a staff member for a period (Kotlin `StaffContract`); amounts in minor units.
 *
 * @property string $id
 * @property string $staff_id
 * @property string $kind
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property string $pay_basis
 * @property int|null $monthly_minor
 * @property int|null $per_session_minor
 * @property string $currency
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'people_staff_contract')]
#[UseFactory(StaffContractFactory::class)]
final class StaffContract extends Model
{
    /** @use HasFactory<StaffContractFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'monthly_minor' => 'integer',
            'per_session_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
