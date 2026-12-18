<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use JsonSerializable;

/** Contract `TokenResponse` (Kotlin `TokenPair`). */
final readonly class TokenPair implements JsonSerializable
{
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public int $expiresIn,
        public ?string $activeAssignmentId,
        public bool $mfaEnrollmentRequired = false,
        public string $tokenType = 'Bearer',
    ) {}

    public function withMfaEnrollmentRequired(bool $required): self
    {
        return new self($this->accessToken, $this->refreshToken, $this->expiresIn, $this->activeAssignmentId, $required, $this->tokenType);
    }

    /** @return array<string, mixed> in the order Jackson writes the Kotlin data class */
    public function jsonSerialize(): array
    {
        return [
            'accessToken' => $this->accessToken,
            'refreshToken' => $this->refreshToken,
            'expiresIn' => $this->expiresIn,
            'tokenType' => $this->tokenType,
            'activeAssignmentId' => $this->activeAssignmentId,
            'mfaEnrollmentRequired' => $this->mfaEnrollmentRequired,
        ];
    }
}
