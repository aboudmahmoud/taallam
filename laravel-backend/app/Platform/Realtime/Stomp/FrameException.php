<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Stomp;

use RuntimeException;

/** Bytes that are not a STOMP frame we accept; the message is the ERROR frame's `message` header. */
final class FrameException extends RuntimeException {}
