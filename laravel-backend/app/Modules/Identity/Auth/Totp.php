<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use PragmaRX\Google2FA\Google2FA;

/**
 * RFC 6238 codes as `dev.samstevens.totp` makes them in Kotlin: SHA-1, 6 digits, 30-second
 * periods, one period of drift either way, base32 secrets of 32 characters.
 */
final readonly class Totp
{
    private Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA;
        $this->google2fa->setWindow(1);
    }

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function verify(string $secret, string $code): bool
    {
        return preg_match('/^\d{6}$/', $code) === 1 && $this->google2fa->verifyKey($secret, $code) === true;
    }

    /** The current code (tests and the enrolment check). */
    public function now(string $secret): string
    {
        return $this->google2fa->getCurrentOtp($secret);
    }
}
