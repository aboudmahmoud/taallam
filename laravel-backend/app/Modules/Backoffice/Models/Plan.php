<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\DateFormat;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;

/**
 * A plan of the platform (Kotlin `backoffice.plan`). A platform-level row: no tenant_id, read by every institution's
 * subscription and written by operators only.
 *
 * @property string $id
 * @property string $plan_key
 * @property array<string, string|null> $name
 * @property string $pricing
 * @property int $price_minor
 * @property string $currency
 * @property string $billing_cycle
 * @property list<string> $modules
 * @property array<string, int> $limits
 * @property CarbonImmutable $created_at
 */
#[Unguarded]
#[Table(name: 'backoffice_plan', keyType: 'string')]
#[DateFormat('Y-m-d H:i:s.u')]
#[WithoutIncrementing]
final class Plan extends Model
{
    public const null UPDATED_AT = null;

    /** @return array<string, mixed> */
    public function dto(): array
    {
        return [
            'id' => $this->id, 'key' => $this->plan_key, 'name' => $this->name, 'pricing' => $this->pricing,
            'price' => ['amountMinor' => $this->price_minor, 'currency' => $this->currency], 'billingCycle' => $this->billing_cycle,
            'modules' => $this->modules, 'limits' => (object) $this->limits,
        ];
    }

    protected function casts(): array
    {
        return [
            'name' => 'array', 'modules' => 'array', 'limits' => 'array', 'price_minor' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
