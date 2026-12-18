<?php

declare(strict_types=1);

namespace App\Modules\Identity\Tokens;

/** A signed access token and its lifetime in seconds (Kotlin `TokenService.IssuedToken`). */
final readonly class IssuedToken
{
    public function __construct(public string $value, public int $expiresInSeconds) {}
}
