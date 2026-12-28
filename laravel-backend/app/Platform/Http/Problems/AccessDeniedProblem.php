<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/**
 * A required permission is missing (Kotlin `AccessDeniedProblem`): 403 `forbidden`,
 * or 401 `unauthenticated` when the request has no user. The status is decided by
 * {@see ProblemRenderer} from the request context.
 */
final class AccessDeniedProblem extends ProblemException
{
    public function __construct(public readonly string $permission)
    {
        parent::__construct('forbidden', "Missing permission {$permission}");
    }

    public function status(): int
    {
        return 403;
    }
}
