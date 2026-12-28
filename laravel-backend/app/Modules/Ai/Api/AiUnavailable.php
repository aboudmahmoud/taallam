<?php

declare(strict_types=1);

namespace App\Modules\Ai\Api;

use RuntimeException;

/** The provider failed or could not be reached; trying later may work. */
final class AiUnavailable extends RuntimeException {}
