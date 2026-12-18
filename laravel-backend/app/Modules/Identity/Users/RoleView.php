<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Models\Role;
use JsonSerializable;

/** Contract `Role` (Kotlin `RoleView`). */
final readonly class RoleView implements JsonSerializable
{
    public function __construct(private Role $role) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->role->id,
            'key' => $this->role->role_key,
            'name' => $this->role->name,
            'system' => $this->role->system,
            'requiresMfa' => $this->role->requires_mfa,
            'permissions' => $this->role->permissions(),
            'version' => $this->role->currentVersion(),
        ];
    }
}
