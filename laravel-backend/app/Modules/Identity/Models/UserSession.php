<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Identity\UserSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A signed-in device (Kotlin `UserSession`); every access token names one (`sid`).
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $device_id
 * @property string|null $device_name
 * @property string|null $ip
 * @property string|null $active_assignment_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable $last_seen_at
 */
#[Unguarded]
#[Table(name: 'identity_user_session')]
#[UseFactory(UserSessionFactory::class)]
final class UserSession extends Model
{
    /** @use HasFactory<UserSessionFactory> */
    use HasFactory;

    use TenantEntity;

    public function isValid(CarbonImmutable $now): bool
    {
        return $this->revoked_at === null && $this->expires_at->isAfter($now);
    }

    public function revoke(CarbonImmutable $now): void
    {
        $this->revoked_at ??= $now;
    }

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
