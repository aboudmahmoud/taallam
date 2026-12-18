<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Declares neither TenantAware nor SystemJob: dispatching it must fail. */
final class UndeclaredJob implements ShouldQueue
{
    use Queueable;
}
