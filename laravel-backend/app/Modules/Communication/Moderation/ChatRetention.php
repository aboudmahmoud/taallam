<?php

declare(strict_types=1);

namespace App\Modules\Communication\Moderation;

use App\Modules\Communication\Chat\PolicyStore;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;

/**
 * Deletes messages older than the tenant's retention (R24.3, Kotlin `ChatRetention`) unless a report is open on them,
 * and not at all while an export is running. Runs in the tenant's system context.
 */
final readonly class ChatRetention
{
    public function __construct(private PolicyStore $policies) {}

    /** Returns how many messages were deleted. */
    public function purge(): int
    {
        return TenantDB::transaction(function (): int {
            $days = max(30, $this->policies->current()['retentionDays']);
            if (TenantDB::table('communication_export')->where('status', 'RUNNING')->exists()) {
                return 0;
            }
            $before = Instant::toDb(Instant::now()->modify("-{$days} days"));
            $open = TenantDB::table('communication_message_report')->where('status', 'OPEN')->pluck('message_id')->all();
            $q = TenantDB::table('communication_message')->where('sent_at', '<', $before);
            if ($open !== []) {
                $q->whereNotIn('id', $open);
            }

            // Reports point at messages without a foreign key; replies keep their (now dangling) reference like Kotlin.
            return $q->delete();
        });
    }
}
