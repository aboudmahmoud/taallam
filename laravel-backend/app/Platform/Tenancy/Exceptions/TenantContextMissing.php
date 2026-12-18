<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Exceptions;

use RuntimeException;

/**
 * Tenant-owned data was touched without a tenant in context. Fail-closed counterpart of
 * PostgreSQL's `platform.current_tenant()` raising (03 §5.1 L1); rendered as a 500.
 */
final class TenantContextMissing extends RuntimeException {}
