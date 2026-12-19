<?php

declare(strict_types=1);

namespace App\Modules\Backoffice\Platform;

use App\Modules\Tenancy\TenancyApi;
use App\Platform\Http\Problems\NotFoundProblem;
use App\Platform\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** The platform's own tenant and calendar (Kotlin `PlatformContext`). Every platform endpoint also goes through {@see requireOperator()}. */
final readonly class PlatformContext
{
    public const string ZONE = 'Africa/Cairo';

    public function __construct(private TenancyApi $tenancy, private TenantContext $context) {}

    public function tenantId(): ?string
    {
        return $this->tenancy->findTenantIdByCode(TenancyApi::PLATFORM_CODE);
    }

    public function isOperator(): bool
    {
        $tenant = $this->context->tenantIdOrNull();

        return $tenant !== null && $tenant === $this->tenantId();
    }

    /** Platform data is for operators, whatever permissions a context carries. Others get the same answer as for a missing page. */
    public function requireOperator(): void
    {
        if (! $this->isOperator()) {
            throw new NotFoundProblem('Page', 'platform');
        }
    }

    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONE)->startOfDay();
    }
}
