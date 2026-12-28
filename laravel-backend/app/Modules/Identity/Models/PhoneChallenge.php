<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A code sent to a phone before any institution is known (ADR-0025). Not a tenant table: the
 * phone is proven first, the institutions come after.
 *
 * @property string $id
 * @property string $phone_e164
 * @property string $code_hash
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $expires_at
 * @property int $attempts
 * @property CarbonImmutable|null $consumed_at
 */
#[Table(name: 'identity_phone_challenge', timestamps: false)]
#[Unguarded]
final class PhoneChallenge extends Model
{
    use HasUuids;

    protected $attributes = ['attempts' => 0];

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.u';
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }
}
