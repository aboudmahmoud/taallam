<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Gateway;

use RuntimeException;

/** Turns a STOMP frame away: the message (`unauthenticated`, `forbidden`, …) goes into the ERROR frame, and the session ends. */
final class GatewayRefusal extends RuntimeException {}
