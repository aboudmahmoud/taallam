<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/** The body is not readable as the expected JSON: 400 `malformed-body`. */
final class MalformedBodyProblem extends ProblemException
{
    public function __construct()
    {
        parent::__construct('malformed-body', 'Request body is malformed');
    }

    public function status(): int
    {
        return 400;
    }
}
