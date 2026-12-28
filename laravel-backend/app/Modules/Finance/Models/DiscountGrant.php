<?php

declare(strict_types=1);

namespace App\Modules\Finance\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Finance\DiscountGrantFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A discount granted to a student, approved by a second person (Kotlin `DiscountGrant`).
 *
 * @property string $id
 * @property string $student_id
 * @property string $rule_id
 * @property int $amount_minor
 * @property string $currency
 * @property string|null $justification
 * @property string $status
 * @property string|null $requested_by
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $review_comment
 * @property int $applied_minor
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'finance_discount_grant')]
#[UseFactory(DiscountGrantFactory::class)]
final class DiscountGrant extends Model
{
    /** @use HasFactory<DiscountGrantFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'reviewed_at' => 'immutable_datetime',
            'applied_minor' => 'integer',
            'version' => 'integer',
        ];
    }
}
