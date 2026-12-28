<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

enum ScopeType: string
{
    case Tenant = 'TENANT';
    case Branch = 'BRANCH';
    case Department = 'DEPARTMENT';
    case Assignments = 'ASSIGNMENTS';
    case Children = 'CHILDREN';
    case Self = 'SELF';
}
