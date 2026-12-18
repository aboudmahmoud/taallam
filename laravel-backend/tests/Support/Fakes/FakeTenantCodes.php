<?php

declare(strict_types=1);

namespace Tests\Support\Fakes;

use App\Platform\Tenancy\Contracts\TenantCodeResolver;

/** Tenant codes for tests: code => tenant id. */
final readonly class FakeTenantCodes implements TenantCodeResolver
{
    /** @param array<string, string> $codes */
    public function __construct(private array $codes) {}

    public function tenantIdFor(string $code): ?string
    {
        return $this->codes[$code] ?? null;
    }
}
