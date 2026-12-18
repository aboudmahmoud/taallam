<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Platform\Tenancy\AccessScope;

/** Effective permissions and data scope of an active role assignment (Kotlin `ResolvedContext`). */
final readonly class ResolvedContext
{
    /** @param list<string> $permissions */
    public function __construct(public array $permissions, public AccessScope $scope) {}
}
