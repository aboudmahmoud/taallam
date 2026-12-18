<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/**
 * A business rule was violated: 422 with the module's own code
 * (Kotlin `DomainException`). The more specific problems below extend it, as in Kotlin.
 */
class DomainProblem extends ProblemException
{
    public function status(): int
    {
        return 422;
    }
}
