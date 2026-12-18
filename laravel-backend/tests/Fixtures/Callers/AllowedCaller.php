<?php

declare(strict_types=1);

namespace Tests\Fixtures\Callers;

use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;

/** Allow-listed in the test configuration. */
final readonly class AllowedCaller
{
    public function __construct(private SystemAccess $access, private TenantContext $context) {}

    public function tenantAsSystem(string $tenantId): string
    {
        return $this->access->asSystem($tenantId, 'test sweep', fn (): string => $this->context->tenantId());
    }

    public function platformFlag(): bool
    {
        return $this->access->asPlatform('test back office', fn (): bool => $this->context->isPlatform());
    }
}
