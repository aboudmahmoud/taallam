<?php

declare(strict_types=1);

namespace App\Platform\Sync;

use Carbon\CarbonImmutable;

/** An offline write (contract schema SyncOp). */
final readonly class SyncOpCommand
{
    public function __construct(public string $opId, public string $type, public mixed $payload, public ?int $baseVersion, public CarbonImmutable $createdAt) {}
}
