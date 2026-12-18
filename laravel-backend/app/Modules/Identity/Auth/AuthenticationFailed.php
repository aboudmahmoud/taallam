<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Platform\Http\Problems\UnauthenticatedProblem;

/** Any authentication failure (401). The message never reveals whether the account exists. */
final class AuthenticationFailed extends UnauthenticatedProblem
{
    public function __construct(string $code = 'invalid-credentials', string $detail = 'Invalid credentials')
    {
        parent::__construct($code, $detail);
    }
}
