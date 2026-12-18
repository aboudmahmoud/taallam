<?php

declare(strict_types=1);

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Models\RoleAssignment;
use JsonSerializable;

/** Contract `RoleAssignment` (Kotlin `AssignmentView`). */
final readonly class AssignmentView implements JsonSerializable
{
    public function __construct(private RoleAssignment $assignment, private ?string $roleKey) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $a = $this->assignment;

        return [
            'id' => $a->id,
            'userId' => $a->user_id,
            'roleId' => $a->role_id,
            'roleKey' => $this->roleKey,
            'scopeType' => $a->scope_type->value,
            'scopeId' => $a->scope_id,
            'validFrom' => $a->valid_from->toDateString(),
            'validTo' => $a->valid_to?->toDateString(),
        ];
    }
}
