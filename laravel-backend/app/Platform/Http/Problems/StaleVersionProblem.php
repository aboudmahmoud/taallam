<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/** `If-Match` (or an optimistic update) found a newer version: 412 `stale-version`. */
final class StaleVersionProblem extends ProblemException
{
    public function __construct()
    {
        parent::__construct('stale-version', 'The record was changed by someone else; reload and retry');
    }

    public function status(): int
    {
        return 412;
    }
}
