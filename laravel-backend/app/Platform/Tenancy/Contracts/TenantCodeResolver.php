<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Contracts;

/**
 * Resolves the public tenant code of an anonymous request (`X-Tenant-Code`) to a tenant id.
 * Implemented by the tenancy module.
 */
interface TenantCodeResolver
{
    public function tenantIdFor(string $code): ?string;
}
