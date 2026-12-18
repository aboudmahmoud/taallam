<?php

declare(strict_types=1);

namespace App\Modules\Identity\Auth;

use JsonSerializable;

/** An account offered on the sign-in screen (contract `QuickAccount`): stage one-tap or phone sign-in. */
final readonly class QuickAccount implements JsonSerializable
{
    /**
     * @param  array<string, string|null>  $tenantName
     * @param  array<string, string|null>  $roleName
     */
    public function __construct(
        public string $tenantCode,
        public array $tenantName,
        public string $userId,
        public string $displayName,
        public string $roleKey,
        public array $roleName,
    ) {}

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
