<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Tokens\TokenService;

/** `GET /.well-known/jwks.json`: the public keys that verify access tokens. */
final readonly class JwksController
{
    public function __construct(private TokenService $tokens) {}

    /** @return array{keys: list<array<string, string>>} */
    public function __invoke(): array
    {
        return $this->tokens->publicJwks();
    }
}
