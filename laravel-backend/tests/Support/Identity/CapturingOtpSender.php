<?php

declare(strict_types=1);

namespace Tests\Support\Identity;

use App\Modules\Identity\Api\OtpSender;

/** Keeps the last code sent to each destination (Kotlin test `CapturingOtpSender`). */
final class CapturingOtpSender implements OtpSender
{
    /** @var array<string, string> destination => code */
    public array $codes = [];

    public function send(string $destination, string $code, string $purpose, string $locale): void
    {
        $this->codes[$destination] = $code;
    }

    public static function install(): self
    {
        $sender = new self;
        app()->instance(OtpSender::class, $sender);

        return $sender;
    }
}
