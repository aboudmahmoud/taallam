<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

/** Delivers one-time codes (Kotlin `OtpSender`). The notification module provides the SMS adapter. */
interface OtpSender
{
    public function send(string $destination, string $code, string $purpose, string $locale): void;
}
