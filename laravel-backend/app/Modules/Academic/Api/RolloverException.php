<?php

declare(strict_types=1);

namespace App\Modules\Academic\Api;

/** A student handled differently by the rollover: action and, for a move, the target class. */
final readonly class RolloverException
{
    public function __construct(public string $studentId, public string $action, public ?string $targetClassId) {}
}
