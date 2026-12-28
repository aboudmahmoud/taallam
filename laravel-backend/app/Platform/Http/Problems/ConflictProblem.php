<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/** 409 with a module code and optional extra members such as `conflicts[]` (Kotlin `ConflictException`). */
class ConflictProblem extends DomainProblem
{
    public function status(): int
    {
        return 409;
    }
}
