<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Exceptions;

use LogicException;

/**
 * Code outside the allow-list (config tenancy.system_callers) tried to set or elevate the tenant
 * context (03 §5.1 L6). A programming error: rendered as a 500.
 */
final class SystemAccessDenied extends LogicException {}
