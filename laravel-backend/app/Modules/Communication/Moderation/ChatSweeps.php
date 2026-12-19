<?php

declare(strict_types=1);

namespace App\Modules\Communication\Moderation;

use App\Modules\Communication\Announcements\AnnouncementService;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Periodic chat work of every active tenant, as its system (Kotlin `ChatRetention.sweep`, `AnnouncementScheduler.sweep`). */
final readonly class ChatSweeps
{
    public function __construct(private TenancyApi $tenancy, private SystemAccess $system, private ChatRetention $retention, private AnnouncementService $announcements) {}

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

    /** Sends the scheduled announcements that are due; returns how many were sent. */
    public function announcements(): int
    {
        $sent = 0;
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $sent += $this->system->asSystem($tenant, 'scheduled announcements', function (): int {
                    $n = 0;
                    foreach ($this->announcements->due() as $id) {
                        $n += $this->announcements->deliver($id) > 0 ? 1 : 0;
                    }

                    return $n;
                });
            } catch (Throwable $e) {
                Log::error("Scheduled announcements failed for tenant {$tenant}: ".$e->getMessage());
            }
        }

        return $sent;
    }
}
