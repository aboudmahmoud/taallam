<?php

declare(strict_types=1);

namespace App\Modules\Finance\Api;

/** A payer who is not an enrolled student (a tutoring external learner, R26.2). */
final readonly class ExternalPayer
{
    public function __construct(public string $id, public string $branchId, public string $displayName, public ?string $userId) {}
}
