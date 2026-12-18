<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;

/**
 * One permission of a role (identity_role_permission, Kotlin `@ElementCollection`). The table has
 * no tenant_id: it is reached only through its tenant-scoped {@see Role}.
 *
 * @property string $role_id
 * @property string $permission
 */
#[Unguarded]
#[Table(name: 'identity_role_permission', key: false, incrementing: false, timestamps: false)]
final class RolePermission extends Model {}
