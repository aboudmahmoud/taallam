<?php

declare(strict_types=1);

namespace App\Platform\Queue;

use LogicException;

/**
 * A job was dispatched that declares neither TenantAware nor #[SystemJob], or a TenantAware job
 * was dispatched without a tenant in context.
 */
final class MissingJobContext extends LogicException {}
