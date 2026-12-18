<?php

declare(strict_types=1);

namespace App\Platform\Tenancy\Exceptions;

use LogicException;

/**
 * A write would create, move or change a row of another tenant (03 §5.1 L2). Always a programming
 * error: rendered as a 500 and logged.
 */
final class CrossTenantWrite extends LogicException {}
