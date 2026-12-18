<?php

declare(strict_types=1);

namespace Tests\Fixtures\Callers;

use App\Platform\Tenancy\RequestContext;
use App\Platform\Tenancy\SystemAccess;
use App\Platform\Tenancy\TenantContext;

/** Not allow-listed: every elevation must fail. */
final readonly class RogueCaller
{
    public function __construct(private SystemAccess $access, private TenantContext $context) {}

    public function asSystem(string $tenantId): mixed
    {
        return $this->access->asSystem($tenantId, 'rogue', fn (): string => 'reached');
    }

    public function asPlatform(): mixed
    {
        return $this->access->asPlatform('rogue', fn (): string => 'reached');
    }

    public function setContext(string $tenantId): void
    {
        $this->context->set(new RequestContext($tenantId));
    }

    public function runWith(string $tenantId): mixed
    {
        return $this->context->runWith(new RequestContext($tenantId), fn (): string => 'reached');
    }
}
