<?php

declare(strict_types=1);

namespace App\Modules\Communication\Moderation;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Periodic chat work of every active tenant, as its system (Kotlin `ChatRetention.sweep`). */
final readonly class ChatSweeps
{
    public function __construct(private TenancyApi $tenancy, private SystemAccess $system, private ChatRetention $retention) {}

    /** Returns the number of messages deleted, all tenants together. */
    public function retention(): int
    {
        $deleted = 0;
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $deleted += $this->system->asSystem($tenant, 'chat retention', $this->retention->purge(...));
            } catch (Throwable $e) {
                Log::error("Chat retention failed for tenant {$tenant}: ".$e->getMessage());
            }
        }

        return $deleted;
    }
}
