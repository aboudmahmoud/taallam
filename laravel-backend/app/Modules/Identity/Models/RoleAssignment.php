<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Api\ScopeType;
use App\Platform\Persistence\TenantEntity;
use Carbon\CarbonImmutable;
use Database\Factories\Identity\RoleAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A role held by a user over a data scope, for a period (Kotlin `RoleAssignment`).
 *
 * @property string $id
 * @property string $user_id
 * @property string $role_id
 * @property ScopeType $scope_type
 * @property string|null $scope_id
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property CarbonImmutable|null $deleted_at
 */
#[Unguarded]
#[Table(name: 'identity_role_assignment')]
#[UseFactory(RoleAssignmentFactory::class)]
final class RoleAssignment extends Model
{
    /** @use HasFactory<RoleAssignmentFactory> */
    use HasFactory;

    use TenantEntity;

    /** Kotlin `isActiveOn`: not deleted, and the day within valid_from..valid_to. */
    public function isActiveOn(CarbonImmutable $day): bool
    {
        $day = $day->startOfDay();

        return $this->deleted_at === null
            && ! $day->isBefore($this->valid_from->startOfDay())
            && ($this->valid_to === null || ! $day->isAfter($this->valid_to->startOfDay()));
    }

    protected function casts(): array
    {
        return [
            'scope_type' => ScopeType::class,
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
