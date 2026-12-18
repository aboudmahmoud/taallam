<?php

declare(strict_types=1);

namespace App\Platform\Http\Problems;

/**
 * 404 `not-found` (Kotlin `NotFoundException`). Also used for records of another tenant
 * or outside the caller's data scope: never 403, so existence does not leak (05 §4).
 */
class NotFoundProblem extends DomainProblem
{
    public function __construct(string $entity, string|int $id)
    {
        parent::__construct('not-found', "{$entity} {$id} not found");
    }

    public function status(): int
    {
        return 404;
    }
}
