<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Auth\AuthService;
use App\Platform\RunMode;

/** Sign-in endpoints (Kotlin `AuthController`). */
final readonly class AuthController
{
    public function __construct(private AuthService $auth, private RunMode $mode) {}

    /**
     * `GET /api/v1/public/sign-in-mode`: what the sign-in screen has to know about the server
     * (contract `SignInMode`).
     *
     * @return array{mode: string, accounts: list<mixed>}
     */
    public function signInMode(): array
    {
        return ['mode' => strtoupper($this->mode->value), 'accounts' => $this->auth->quickAccounts()];
    }
}
