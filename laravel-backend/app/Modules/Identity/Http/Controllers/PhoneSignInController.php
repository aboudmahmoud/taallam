<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Auth\Audience;
use App\Modules\Identity\Auth\PhoneSignIn;
use App\Platform\Http\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Phone-first sign-in of the student and parent apps (ADR-0025). The token grant is `phone`. */
final readonly class PhoneSignInController
{
    public function __construct(private PhoneSignIn $phones) {}

    /** `POST /api/v1/auth/phone/request` → 202 (contract `OtpIssued`). */
    public function requestPhoneCode(Request $request): JsonResponse
    {
        $body = $request->validate(['phone' => ['required', 'string'], 'locale' => ['nullable', 'string']]);

        return response()->json($this->phones->requestCode((string) $body['phone'], Input::string($body, 'locale') ?? 'ar'), 202);
    }

    /**
     * `POST /api/v1/auth/phone/accounts` (contract `PhoneAccounts`).
     *
     * @return array{accounts: list<mixed>}
     */
    public function phoneAccounts(Request $request): array
    {
        $body = $request->validate([
            'challengeId' => ['required', 'uuid'], 'code' => ['required', 'string'], 'audience' => ['nullable', Rule::in(array_column(Audience::cases(), 'value'))],
        ]);

        return ['accounts' => $this->phones->accounts(strtolower((string) $body['challengeId']), (string) $body['code'], Audience::tryFrom(Input::string($body, 'audience') ?? ''))];
    }
}
