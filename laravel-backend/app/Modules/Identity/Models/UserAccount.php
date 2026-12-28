<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Api\PersonType;
use App\Platform\Database\TriggerFallbacks;
use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Identity\UserAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A sign-in account (Kotlin `UserAccount`).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $display_name
 * @property string|null $phone_e164
 * @property string|null $email
 * @property string|null $login_code
 * @property string $locale
 * @property PersonType|null $person_type
 * @property string|null $person_id
 * @property UserStatus $status
 * @property string|null $password_hash
 * @property string|null $totp_secret
 * @property bool $mfa_enabled
 * @property int $failed_logins
 * @property CarbonImmutable|null $locked_until
 * @property CarbonImmutable|null $last_login_at
 * @property int $version
 * @property CarbonImmutable|null $deleted_at
 */
#[Unguarded]
#[Table(name: 'identity_user_account')]
#[UseFactory(UserAccountFactory::class)]
final class UserAccount extends Model
{
    /** @use HasFactory<UserAccountFactory> */
    use HasFactory;

    use TenantEntity;

    /** identity_phone_directory where the database has no triggers to keep it ({@see TriggerFallbacks}). */
    protected static function booted(): void
    {
        foreach (['created', 'updated', 'deleted'] as $event) {
            self::registerModelEvent($event, static fn (self $account) => TriggerFallbacks::syncPhoneDirectory($account, $event));
        }
    }

    public const int MAX_FAILED = 5;

    public const int LOCK_SECONDS = 15 * 60;

    /** @var array<string, mixed> */
    protected $attributes = ['locale' => 'ar', 'status' => 'ACTIVE', 'mfa_enabled' => false, 'failed_logins' => 0];

    public function isLocked(CarbonImmutable $now): bool
    {
        return $this->status === UserStatus::Locked || ($this->locked_until !== null && $this->locked_until->isAfter($now));
    }

    public function registerFailedLogin(CarbonImmutable $now): void
    {
        $this->failed_logins++;
        if ($this->failed_logins >= self::MAX_FAILED) {
            $this->locked_until = $now->addSeconds(self::LOCK_SECONDS);
            $this->failed_logins = 0;
        }
    }

    public function registerSuccessfulLogin(CarbonImmutable $now): void
    {
        $this->failed_logins = 0;
        $this->locked_until = null;
        $this->last_login_at = $now;
        if ($this->status === UserStatus::Invited) {
            $this->status = UserStatus::Active;
        }
    }

    protected function casts(): array
    {
        return [
            'person_type' => PersonType::class,
            'status' => UserStatus::class,
            'mfa_enabled' => 'boolean',
            'failed_logins' => 'integer',
            'locked_until' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
