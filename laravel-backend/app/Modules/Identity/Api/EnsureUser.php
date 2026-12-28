<?php

declare(strict_types=1);

namespace App\Modules\Identity\Api;

use SensitiveParameter;

/** Kotlin `EnsureUser`: an account to create, or to find by phone, e-mail or login code. */
final readonly class EnsureUser
{
    public function __construct(
        public string $displayName,
        public ?string $phone = null,
        public ?string $email = null,
        public ?string $loginCode = null,
        #[SensitiveParameter] public ?string $initialPassword = null,
        public string $locale = 'ar',
        public ?PersonType $personType = null,
        public ?string $personId = null,
    ) {}
}
