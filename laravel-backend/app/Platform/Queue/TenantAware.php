<?php

declare(strict_types=1);

namespace App\Platform\Queue;

/**
 * Marks a queued job that runs in the context it was dispatched from (03 §5.2): tenant, user,
 * permissions and scope are captured into the payload at dispatch and restored around the job by
 * {@see RestoreTenantContext}. Dispatching it without a tenant in context throws.
 */
trait TenantAware {}
