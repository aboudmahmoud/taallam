<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Platform\Persistence\TenantEntity;
use Database\Factories\Identity\RoleFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A role: a named set of permissions (Kotlin `Role`). Permissions live in identity_role_permission.
 *
 * @property string $id
 * @property string $role_key
 * @property array<string, string|null> $name
 * @property bool $system
 * @property bool $requires_mfa
 * @property int $version
 * @property-read Collection<int, RolePermission> $permissionRows
 */
#[Unguarded]
#[Table(name: 'identity_role')]
#[UseFactory(RoleFactory::class)]
final class Role extends Model
{
    /** @use HasFactory<RoleFactory> */
    use HasFactory;

    use TenantEntity;

    /** @var array<string, mixed> */
    protected $attributes = ['system' => false, 'requires_mfa' => false];

    /** @return HasMany<RolePermission, $this> */
    public function permissionRows(): HasMany
    {
        return $this->hasMany(RolePermission::class, 'role_id');
    }

    /** @return list<string> sorted */
    public function permissions(): array
    {
        $permissions = $this->permissionRows->pluck('permission')->map(strval(...))->all();
        sort($permissions);

        return $permissions;
    }

    /** @param iterable<string> $permissions replaces the role's permissions */
    public function syncPermissions(iterable $permissions): void
    {
        $this->permissionRows()->delete();
        foreach (array_unique([...$permissions]) as $permission) {
            $this->permissionRows()->create(['permission' => $permission]);
        }
        $this->unsetRelation('permissionRows');
    }

    protected function casts(): array
    {
        return [
            'name' => 'array',
            'system' => 'boolean',
            'requires_mfa' => 'boolean',
            'version' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
            'deleted_at' => 'immutable_datetime',
        ];
    }
}
