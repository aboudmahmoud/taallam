<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use App\Platform\Time\Instant;
use DateTimeInterface;
use JsonSerializable;

/** Contract `OtpIssued`. `code` is given back only outside production, where the screen shows it. */
final readonly class OtpIssued implements JsonSerializable
{
    public function __construct(
        public string $challengeId,
        public DateTimeInterface $expiresAt,
        public int $resendAfterSeconds,
        public ?string $code = null,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'challengeId' => $this->challengeId,
            'expiresAt' => Instant::toJson($this->expiresAt),
            'resendAfterSeconds' => $this->resendAfterSeconds,
            'code' => $this->code,
        ];
    }
}
