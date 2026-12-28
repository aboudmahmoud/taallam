<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/** 403 forbidden by a business rule, with a module code (Kotlin `ForbiddenException`). */
class ForbiddenProblem extends DomainProblem
{
    public function status(): int
    {
        return 403;
    }
}
