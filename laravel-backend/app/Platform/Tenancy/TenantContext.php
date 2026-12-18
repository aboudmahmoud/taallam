<?php

declare(strict_types=1);

namespace App\Platform\Tenancy;

use App\Platform\Tenancy\Exceptions\TenantContextMissing;
use Closure;

/**
 * The current {@see RequestContext} (Kotlin `TaallamContext`), a scoped container instance: new per
 * request and per queued job, and cleared explicitly at request start/end and around jobs.
 *
 * Reading the tenant without one throws {@see TenantContextMissing}: there is no "no tenant means all
 * tenants" path. Cross-tenant work goes through {@see SystemAccess}; setting a context is
 * allowed only from allow-listed code ({@see CallerGuard}).
 */
final class TenantContext
{
    private ?RequestContext $current = null;

    public function current(): ?RequestContext
    {
        return $this->current;
    }

    public function require(): RequestContext
    {
        return $this->current ?? throw new TenantContextMissing('No request context');
    }

    public function tenantId(): string
    {
        return $this->current->tenantId ?? throw new TenantContextMissing('No tenant in context');
    }

    public function tenantIdOrNull(): ?string
    {
        return $this->current?->tenantId;
    }

    public function userIdOrNull(): ?string
    {
        return $this->current?->userId;
    }

    public function hasTenant(): bool
    {
        return $this->current?->tenantId !== null;
    }

    /** Platform operator path that may read across tenants (03 §5.1 L6). */
    public function isPlatform(): bool
    {
        return $this->current?->platform === true;
    }

    /**
     * Only allow-listed code may set a context ({@see CallerGuard}); clearing is always allowed.
     */
    public function set(?RequestContext $context): void
    {
        if ($context !== null) {
            CallerGuard::assertAllowed('Setting the tenant context');
        }

        $this->current = $context;
    }

    public function clear(): void
    {
        $this->current = null;
    }

    /**
     * Runs `$callback` with `$context` and restores the previous context afterwards, also on failure.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runWith(RequestContext $context, Closure $callback): mixed
    {
        CallerGuard::assertAllowed('Running in another tenant context');
        $previous = $this->current;
        $this->current = $context;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }
}
