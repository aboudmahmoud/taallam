<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use JsonSerializable;

/** Contract `RoleContext` (Kotlin `ContextView`): one role assignment the user can act in. */
final readonly class ContextView implements JsonSerializable
{
    public function __construct(private RoleAssignment $assignment, private Role $role) {}

    public function assignmentId(): string
    {
        return $this->assignment->id;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'assignmentId' => $this->assignment->id,
            'roleKey' => $this->role->role_key,
            'roleName' => $this->role->name,
            'scopeType' => $this->assignment->scope_type->value,
            'scopeId' => $this->assignment->scope_id,
        ];
    }
}
