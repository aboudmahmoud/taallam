<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Auth\AuthService;
use App\Modules\Identity\Models\OtpPurpose;
use App\Platform\Http\Input;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** One-time codes for a known institution (Kotlin `AuthController.requestOtp`). */
final readonly class OtpController
{
    public function __construct(private AuthService $auth) {}

    /** `POST /api/v1/auth/otp/request` → 202 (contract `OtpIssued`). */
    public function requestOtp(Request $request): JsonResponse
    {
        $body = $request->validate([
            'tenantCode' => ['required', 'string'],
            'destination' => ['required', 'string'],
            'purpose' => ['nullable', Rule::in(array_column(OtpPurpose::cases(), 'value'))],
            'locale' => ['nullable', 'string'],
        ]);
        $purpose = OtpPurpose::tryFrom(Input::string($body, 'purpose') ?? '') ?? OtpPurpose::Login;

        return response()->json($this->auth->requestOtp((string) $body['tenantCode'], (string) $body['destination'], $purpose, Input::string($body, 'locale') ?? 'ar'), 202);
    }
}
