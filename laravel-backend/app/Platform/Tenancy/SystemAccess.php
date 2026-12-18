<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Audit\AuditTrail;
use Closure;

/**
 * The explicit, audited ways to act without a user's own context (03 §5.1 L6; Kotlin
 * `TenantTransactions.asSystem` / `TaallamContext.runAsTenant` and the platform RLS policies):
 *
 *  - asSystem(): a system actor with every permission inside ONE tenant (jobs, consumers, sweeps,
 *    phone sign-in, provisioning);
 *  - asPlatform(): a platform path with no tenant whose model reads cross tenants (back office,
 *    support sessions, phone directory);
 *
 * Both require a reason, are allowed only from allow-listed classes ({@see CallerGuard}), write an
 * audit entry, and restore the previous context afterwards, also on failure.
 */
final readonly class SystemAccess
{
    public function __construct(
        private TenantContext $context,
        private AuditTrail $audit,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asSystem(string $tenantId, string $reason, Closure $callback, ?string $userId = null): mixed
    {
        $caller = CallerGuard::assertAllowed('asSystem');
        $current = $this->context->current();

        $system = new RequestContext(
            tenantId: $tenantId,
            userId: $userId,
            permissions: ['*'],
            scope: AccessScope::tenant(),
            locale: $current->locale ?? 'ar',
            requestId: $current?->requestId,
            systemReason: $reason,
        );

        return $this->context->runWith($system, function () use ($tenantId, $reason, $caller, $callback): mixed {
            $this->audit->record('system.access', 'tenant', $tenantId, after: ['reason' => $reason, 'caller' => $caller], tenantId: $tenantId);

            return $callback();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asPlatform(string $reason, Closure $callback): mixed
    {
        $caller = CallerGuard::assertAllowed('asPlatform');
        $current = $this->context->current();

        $platform = new RequestContext(
            tenantId: null,
            userId: $current?->userId,
            sessionId: $current?->sessionId,
            permissions: $current->permissions ?? [],
            scope: AccessScope::platform(),
            locale: $current->locale ?? 'ar',
            requestId: $current?->requestId,
            systemReason: $reason,
            platform: true,
        );

        $this->audit->record('platform.access', 'platform', null, after: ['reason' => $reason, 'caller' => $caller], tenantId: $current->tenantId ?? AuditTrail::NO_TENANT);

        return $this->context->runWith($platform, $callback);
    }
}
