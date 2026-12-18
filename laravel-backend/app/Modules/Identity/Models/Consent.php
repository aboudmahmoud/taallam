<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Identity\ConsentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Consent given for a purpose, by the subject or a guardian (C14, Kotlin `Consent`).
 *
 * @property string $id
 * @property string $subject_user_id
 * @property string $granted_by_user_id
 * @property ConsentPurpose $purpose
 * @property string $policy_version
 * @property CarbonImmutable $granted_at
 * @property CarbonImmutable|null $revoked_at
 * @property int $version
 */
#[Unguarded]
#[Table(name: 'identity_consent')]
#[UseFactory(ConsentFactory::class)]
final class Consent extends Model
{
    /** @use HasFactory<ConsentFactory> */
    use HasFactory;

    use TenantEntity;

    protected function casts(): array
    {
        return [
            'purpose' => ConsentPurpose::class,
            'granted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
