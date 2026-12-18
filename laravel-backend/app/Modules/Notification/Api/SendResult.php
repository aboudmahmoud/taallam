<?php

declare(strict_types=1);

namespace App\Modules\Notification\Api;

/** Outcome of one delivery (Kotlin `SendResult`): sent, a destination that will never work, or a temporary failure. */
final readonly class SendResult
{
    public const string SENT = 'sent';

    public const string INVALID_DESTINATION = 'invalid-destination';

    public const string FAILED = 'failed';

    private function __construct(public string $kind, public ?string $provider = null, public ?string $providerMessageId = null, public ?string $reason = null) {}

    public static function sent(string $provider, ?string $providerMessageId = null): self
    {
        return new self(self::SENT, $provider, $providerMessageId);
    }

    public static function invalidDestination(string $reason): self
    {
        return new self(self::INVALID_DESTINATION, reason: $reason);
    }

    public static function failed(string $reason): self
    {
        return new self(self::FAILED, reason: $reason);
    }

    public function isSent(): bool
    {
        return $this->kind === self::SENT;
    }
}
