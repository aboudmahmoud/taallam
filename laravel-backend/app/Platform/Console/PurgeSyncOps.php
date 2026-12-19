<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\Tenancy\SystemAccess;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for offline op outcomes (Kotlin `SyncOpPurger`, ADR-0006): deletes rows older than 30 days of every tenant.
 *
 * @tenant-reviewed Cross-tenant on purpose: the only statement is a DELETE with an explicit
 * `created_at <` predicate, run on the platform path with an audit entry.
 */
#[Description('Delete recorded offline sync op outcomes older than 30 days')]
#[Signature('platform:purge-sync-ops')]
final class PurgeSyncOps extends Command
{
    public function handle(SystemAccess $system): int
    {
        $cutoff = now()->utc()->subDays(30)->format('Y-m-d H:i:s.u');
        $deleted = $system->asPlatform('retention', fn (): int => DB::table('platform_sync_op')
            ->where('created_at', '<', $cutoff)
            ->delete());

        $this->info("Deleted {$deleted} sync op outcomes");

        return self::SUCCESS;
    }
}
