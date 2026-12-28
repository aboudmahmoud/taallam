<?php

declare(strict_types=1);

namespace App\Platform\Realtime\Gateway;

/** A JSON message for a user's queue. `$userId` is empty for a reply to the sender's own session. */
final readonly class Outbound
{
    public function __construct(public string $destination, public string $json, public string $userId = '') {}
}
