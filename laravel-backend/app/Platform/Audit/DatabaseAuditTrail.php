<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes audit_audit_event rows.
 *
 * @tenant-reviewed The tenant is set explicitly from the context (or the target tenant of a system
 * or platform access); nothing is read.
 */
final readonly class DatabaseAuditTrail implements AuditTrail
{
    public function __construct(private TenantContext $context) {}

    public function record(string $action, string $entityType, ?string $entityId, ?array $before = null, ?array $after = null, ?string $tenantId = null): void
    {
        $current = $this->context->current();
        $request = app()->bound('request') ? resolve('request') : null;
        $request = $request instanceof Request && ! app()->runningInConsole() ? $request : null;

        DB::table('audit_audit_event')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenantId ?? $current->tenantId ?? self::NO_TENANT,
            'actor_user_id' => $current?->userId,
            'support_session_id' => $current?->supportSessionId,
            'action' => mb_substr($action, 0, 191),
            'entity_type' => mb_substr($entityType, 0, 64),
            'entity_id' => $entityId,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'request_id' => $current?->requestId,
            'at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);
    }
}
