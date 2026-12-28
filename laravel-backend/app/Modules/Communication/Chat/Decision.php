<?php

declare(strict_types=1);

namespace App\Modules\Communication\Chat;

/** Outcome of a policy check (Kotlin `Decision`); $reason is the problem code when not allowed. */
final readonly class Decision
{
    public function __construct(public bool $allowed, public bool $supervised = false, public ?string $reason = null) {}

    public static function denied(string $reason = 'chat-policy-denied'): self
    {
        return new self(false, false, $reason);
    }
}
