<?php

declare(strict_types=1);

namespace App\Platform\Console;

use App\Platform\Http\Middleware\Idempotency;
use App\Platform\Tenancy\SystemAccess;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retention for stored idempotent responses (PostgreSQL policy `retention_purge`, 04 §6.2):
 * deletes rows older than 24 h of every tenant.
 *
 * @tenant-reviewed Cross-tenant on purpose: the only statement is a DELETE with an explicit
 * `created_at <` predicate, run on the platform path with an audit entry.
 */
#[Description('Delete stored Idempotency-Key responses older than 24 hours')]
#[Signature('platform:purge-idempotency-keys')]
final class PurgeIdempotencyKeys extends Command
{
    public function handle(SystemAccess $system): int
    {
        $cutoff = now()->utc()->subHours(Idempotency::TTL_HOURS)->format('Y-m-d H:i:s.u');
        $deleted = $system->asPlatform('retention', fn (): int => DB::table('platform_idempotency_key')
            ->where('created_at', '<', $cutoff)
            ->delete());

        $this->info("Deleted {$deleted} idempotency keys");

        return self::SUCCESS;
    }
}
