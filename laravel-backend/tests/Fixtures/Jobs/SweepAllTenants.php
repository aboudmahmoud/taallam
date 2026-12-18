<?php

declare(strict_types=1);

namespace Tests\Fixtures\Jobs;

use App\Platform\Queue\SystemJob;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

#[SystemJob('test sweep over all tenants')]
final class SweepAllTenants implements ShouldQueue
{
    use Queueable;

    public static ?bool $hadContext = null;

    public function handle(TenantContext $context): void
    {
        self::$hadContext = $context->current() !== null;
    }
}
