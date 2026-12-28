<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Users\IdentityService;
use App\Platform\Http\Input;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;

/** TOTP enrolment of the signed-in user (Kotlin `AuthController.enrollTotp/verifyTotp`). */
final readonly class MfaController
{
    public function __construct(private IdentityService $identity) {}

    /**
     * `POST /api/v1/auth/mfa/totp`: starts enrolment.
     *
     * @return array{otpauthUri: string}
     */
    public function enrollTotp(): array
    {
        return ['otpauthUri' => $this->identity->startTotpEnrollment("Ta'allam")];
    }

    /** `POST /api/v1/auth/mfa/totp/verify` {code} → 204. */
    public function verifyTotp(Request $request): Response
    {
        $body = $request->validate(['code' => ['nullable', 'string']]);
        $this->identity->confirmTotpEnrollment(Input::string($body, 'code') ?? throw new InvalidArgumentException('code is required'));

        return response()->noContent();
    }
}
