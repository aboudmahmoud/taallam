<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/** 401 (Kotlin `UnauthenticatedException`), e.g. `invalid-credentials`. */
class UnauthenticatedProblem extends DomainProblem
{
    public function __construct(string $code = 'unauthenticated', string $detail = 'Authentication required')
    {
        parent::__construct($code, $detail);
    }

    public function status(): int
    {
        return 401;
    }
}
