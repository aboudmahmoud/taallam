<?php

declare(strict_types=1);

namespace App\Platform\Queue;

use Attribute;

/**
 * Declares a queued job that runs without any tenant context (sweeps over all tenants, outbox
 * relay). Such a job reaches tenant data only through SystemAccess, with this reason.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class SystemJob
{
    public function __construct(public string $reason) {}
}
