<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Identity\OtpChallengeFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code sent to a phone or e-mail, stored as the SHA-256 hex of the code (Kotlin `OtpChallenge`).
 *
 * @property string $id
 * @property string $destination
 * @property OtpPurpose $purpose
 * @property string $code_hash
 * @property CarbonImmutable $expires_at
 * @property int $attempts
 * @property CarbonImmutable|null $consumed_at
 * @property CarbonImmutable $created_at
 */
#[Unguarded]
#[Table(name: 'identity_otp_challenge')]
#[UseFactory(OtpChallengeFactory::class)]
final class OtpChallenge extends Model
{
    /** @use HasFactory<OtpChallengeFactory> */
    use HasFactory;

    use TenantEntity;

    public const int MAX_ATTEMPTS = 5;

    /** @var array<string, mixed> */
    protected $attributes = ['attempts' => 0];

    public function usable(CarbonImmutable $now): bool
    {
        return $this->consumed_at === null && $this->expires_at->isAfter($now) && $this->attempts < self::MAX_ATTEMPTS;
    }

    protected function casts(): array
    {
        return [
            'purpose' => OtpPurpose::class,
            'expires_at' => 'immutable_datetime',
            'attempts' => 'integer',
            'consumed_at' => 'immutable_datetime',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
