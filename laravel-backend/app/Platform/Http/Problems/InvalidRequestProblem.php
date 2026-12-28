<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/** 400 `invalid-request` (Kotlin `IllegalArgumentException`, e.g. a malformed `If-Match`). */
final class InvalidRequestProblem extends ProblemException
{
    public function __construct(string $detail)
    {
        parent::__construct('invalid-request', $detail);
    }

    public function status(): int
    {
        return 400;
    }
}
