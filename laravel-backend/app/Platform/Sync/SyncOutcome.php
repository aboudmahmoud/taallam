<?php

declare(strict_types=1);

namespace App\Platform\Sync;

/** What an op handler did: applied (with its result) or a conflict (with the server's version). */
final readonly class SyncOutcome
{
    private function __construct(public bool $applied, public mixed $value) {}

    public static function applied(mixed $result): self
    {
        return new self(true, $result);
    }

    public static function conflict(mixed $serverVersion): self
    {
        return new self(false, $serverVersion);
    }
}
