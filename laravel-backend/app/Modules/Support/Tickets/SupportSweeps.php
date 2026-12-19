<?php

declare(strict_types=1);

namespace App\Modules\Support\Tickets;

use App\Modules\Identity\IdentityApi;
use App\Modules\Support\SupportAccess;
use App\Modules\Tenancy\TenancyApi;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantDB;
use App\Platform\Time\Instant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Announces overdue tickets once (R10.3) and plans whose review date has come (R10.4), in every tenant (Kotlin
 * `SupportSweeps`, every 10 minutes). Allow-listed in `tenancy.system_callers`.
 */
final readonly class SupportSweeps
{
    public function __construct(private TenancyApi $tenancy, private SystemAccess $system, private IdentityApi $identity, private SupportAccess $access) {}

    public function sweep(): int
    {
        $n = 0;
        foreach ($this->tenancy->activeTenantIds() as $tenant) {
            try {
                $n += $this->system->asSystem($tenant, 'support sweep', fn (): int => $this->overdueTickets() + $this->reviewsDue());
            } catch (Throwable $e) {
                Log::error("Support sweep failed for tenant {$tenant}: ".$e->getMessage());
            }
        }

        return $n;
    }

    /** In a tenant context; returns the tickets announced. */
    public function overdueTickets(): int
    {
        return TenantDB::transaction(function (): int {
            $now = Instant::toDb($this->access->now());
            $due = TenantDB::table('support_ticket')->whereIn('status', ['OPEN', 'IN_PROGRESS'])->whereNull('sla_notified_at')->where('sla_due_at', '<', $now)
                ->limit(500)->lockForUpdate()->get(['id', 'number', 'subject', 'branch_id', 'assignee_id']);
            foreach ($due as $r) {
                $id = (string) $r->id;
                $to = $r->assignee_id !== null ? [(string) $r->assignee_id] : $this->identity->usersWithRoles(['branch-manager'], (string) $r->branch_id);
                $this->access->notifySystem($to, 'support.ticket-overdue', ['ticket.number' => (string) $r->number, 'ticket.subject' => (string) $r->subject],
                    "ticket-overdue:{$id}", "/support/tickets/{$id}");
                TenantDB::table('support_ticket')->where('id', $id)->update(['sla_notified_at' => $now]);
            }

            return $due->count();
        });
    }

    /** In a tenant context; reminds owners of active plans due for review. */
    public function reviewsDue(): int
    {
        return TenantDB::transaction(function (): int {
            $today = $this->access->today()->toDateString();
            $due = TenantDB::table('support_improvement_plan')->where('status', 'ACTIVE')->where('reviews_on', '<=', $today)
                ->where(static fn ($w) => $w->whereNull('review_notified_on')->orWhereColumn('review_notified_on', '<', 'reviews_on'))
                ->limit(500)->lockForUpdate()->get(['id', 'owner_id', 'reviews_on']);
            foreach ($due as $r) {
                $id = (string) $r->id;
                $on = substr((string) $r->reviews_on, 0, 10);
                $this->access->notifySystem([(string) $r->owner_id], 'support.plan-review-due', ['plan.reviewsOn' => $on], "plan-review:{$id}:{$on}", "/support/plans/{$id}");
                TenantDB::table('support_improvement_plan')->where('id', $id)->update(['review_notified_on' => $today]);
            }

            return $due->count();
        });
    }
}
